<?php
/**
 * Sync queue: what this store couldn't send to the API, kept to retry.
 *
 * @link       http://eux.com.au
 * @since      2.1.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Keeps order transactions and loyalty sign-ups that failed to send (e.g. the API was down or timed out),
 * retries them on a schedule, and lets the dashboard list, retry and remove them.
 *
 * The API's own log only has what reached it, so failures that never got there are kept here.
 *
 * One row per thing to send (an order, or a customer email). Each failure adds an attempt and sets
 * the next try from RETRY_DELAYS. When the retries run out, or the error won't fix itself (e.g. a
 * validation error), the row needs attention: only a manual retry sends it again.
 *
 * How each type is sent lives with its feature (orders, loyalty), which registers a handler.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Sync_Queue {

	const TYPE_ORDER    = 'order';
	const TYPE_CUSTOMER = 'customer';
	const TYPES         = array( self::TYPE_ORDER, self::TYPE_CUSTOMER );

	/**
	 * Waiting for its next automatic try.
	 */
	const STATUS_RETRYING = 'retrying';

	/**
	 * Out of automatic tries, or an error that won't fix itself: waits for a manual retry.
	 */
	const STATUS_ATTENTION = 'attention';
	const STATUSES         = array( self::STATUS_RETRYING, self::STATUS_ATTENTION );

	/**
	 * Wait before each automatic retry: after the 1st failure, the 2nd, and so on.
	 * After the last one fails, the row needs attention.
	 */
	const RETRY_DELAYS = array(
		5 * MINUTE_IN_SECONDS,
		30 * MINUTE_IN_SECONDS,
		2 * HOUR_IN_SECONDS,
		6 * HOUR_IN_SECONDS,
		DAY_IN_SECONDS,
	);

	/**
	 * HTTP statuses worth trying again: timeouts, conflicts, rate limits and auth (the token may refresh).
	 * Other 4xx (e.g. a validation error) would fail every time. Any 5xx and no response at all are retried too.
	 */
	const RETRY_HTTP_CODES = array( 401, 408, 409, 425, 429 );

	/**
	 * Wait when the order is being synced by another job, before trying again.
	 */
	const BUSY_DELAY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Action Scheduler hook, group and interval for the job that sends rows that are due.
	 */
	const SWEEP_HOOK     = ATRIA_CONNECTOR_OPTION_PREFIX . 'sync_queue_sweep';
	const SWEEP_GROUP    = 'atria-connector';
	const SWEEP_INTERVAL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Most rows one sweep sends, so a long outage is worked through over several runs.
	 */
	const SWEEP_LIMIT = 20;

	/**
	 * What a handler returns after sending a row.
	 *   sent:    sent, and the feature cleared the row (or it had nothing left to send).
	 *   failed:  failed, and the feature recorded the failure.
	 *   busy:    another job is sending the same thing: try again shortly.
	 *   missing: the order or customer no longer exists: the row is removed.
	 */
	const HANDLER_SENT    = 'sent';
	const HANDLER_FAILED  = 'failed';
	const HANDLER_BUSY    = 'busy';
	const HANDLER_MISSING = 'missing';

	/**
	 * Where rows are kept.
	 *
	 * @var Atria_Connector_Sync_Queue_Store|null
	 */
	private static $store = null;

	/**
	 * Senders by type: callable( array $row ) returning a HANDLER_* value.
	 *
	 * @var callable[]
	 */
	private static $handlers = array();

	/**
	 * Register the hooks: the sweep job, and keeping it scheduled.
	 *
	 * @since    2.1.0
	 */
	public static function register_hooks() {
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule_sweep' ) );
	}

	/**
	 * The store rows are kept in (the database table, unless a test set another).
	 *
	 * @since    2.1.0
	 * @return   Atria_Connector_Sync_Queue_Store
	 */
	public static function store() {
		if ( null === self::$store ) {
			self::$store = new Atria_Connector_Sync_Queue_DB_Store();
		}
		return self::$store;
	}

	/**
	 * Use another store, e.g. in memory for tests. Null goes back to the database table.
	 *
	 * @since    2.1.0
	 * @param    Atria_Connector_Sync_Queue_Store|null $store  Store.
	 */
	public static function set_store( $store ) {
		self::$store = $store;
	}

	/**
	 * Register how rows of a type are sent.
	 *
	 * @since    2.1.0
	 * @param    string   $type     A TYPE_* value.
	 * @param    callable $handler  callable( array $row ): a HANDLER_* value.
	 */
	public static function register_handler( $type, $handler ) {
		self::$handlers[ $type ] = $handler;
	}

	/**
	 * Remove every handler (for tests).
	 *
	 * @since    2.1.0
	 */
	public static function reset_handlers() {
		self::$handlers = array();
	}

	/**
	 * The row key for an order.
	 *
	 * @since    2.1.0
	 * @param    int $order_id  Order id.
	 * @return   string
	 */
	public static function order_key( $order_id ) {
		return self::TYPE_ORDER . ':' . (int) $order_id;
	}

	/**
	 * The row key for a customer, by email, so sending the form again replaces the old row.
	 *
	 * @since    2.1.0
	 * @param    string $email  Customer email.
	 * @return   string
	 */
	public static function customer_key( $email ) {
		return self::TYPE_CUSTOMER . ':' . strtolower( trim( (string) $email ) );
	}

	/**
	 * Keep (or update) a row after a failed send, and set when it is tried next.
	 *
	 * @since    2.1.0
	 * @param    array    $item   { type, key, object_id, reference, payload }.
	 * @param    WP_Error $error  Why it failed.
	 * @return   array    The row as kept.
	 */
	public static function record_failure( array $item, WP_Error $error ) {
		$store    = self::store();
		$existing = $store->find_by_key( $item['key'] );
		$attempts = ( $existing ? (int) $existing['attempts'] : 0 ) + 1;
		$code     = self::error_code( $error );
		$retry    = self::is_retryable( $error ) && $attempts <= count( self::RETRY_DELAYS );
		$now      = time();

		$row = array(
			'item_key'      => $item['key'],
			'type'          => $item['type'],
			'object_id'     => (int) $item['object_id'],
			'reference'     => (string) $item['reference'],
			'payload'       => isset( $item['payload'] ) ? $item['payload'] : array(),
			'status'        => $retry ? self::STATUS_RETRYING : self::STATUS_ATTENTION,
			'attempts'      => $attempts,
			'last_error'    => $error->get_error_message(),
			'last_code'     => $code,
			'next_retry_at' => $retry ? self::format_time( $now + self::RETRY_DELAYS[ $attempts - 1 ] ) : null,
			'updated_at'    => self::format_time( $now ),
		);

		if ( $existing ) {
			$store->update( (int) $existing['id'], $row );
			$row = array_merge( $existing, $row );
		} else {
			$row['created_at'] = $row['updated_at'];
			$row['id']         = $store->insert( $row );
		}

		Atria_Connector_Logger::warning(
			sprintf(
				'Sync queue: %s %s failed (attempt %d): %s. %s',
				$item['type'],
				$item['reference'],
				$attempts,
				$error->get_error_message(),
				$retry ? 'Retrying at ' . $row['next_retry_at'] . ' UTC.' : 'Needs attention.'
			)
		);

		return $row;
	}

	/**
	 * Remove a row once it has been sent.
	 *
	 * @since    2.1.0
	 * @param    string $key  Row key.
	 */
	public static function resolve( $key ) {
		$store = self::store();
		$row   = $store->find_by_key( $key );

		if ( $row ) {
			$store->delete( (int) $row['id'] );
			Atria_Connector_Logger::info( sprintf( 'Sync queue: %s %s sent, removed from the queue.', $row['type'], $row['reference'] ) );
		}
	}

	/**
	 * Get the row kept for a key, if any.
	 *
	 * @since    2.1.0
	 * @param    string $key  Row key.
	 * @return   array|null
	 */
	public static function get_by_key( $key ) {
		return self::store()->find_by_key( $key );
	}

	/**
	 * Send one row again.
	 *
	 * @since    2.1.0
	 * @param    int  $id      Row id.
	 * @param    bool $manual  A retry from the dashboard: starts the automatic retries over if it fails again.
	 * @return   array  { outcome: synced|failed|busy|removed|not_found, row: the row after (null when gone) }.
	 */
	public static function run( $id, $manual = false ) {
		$store = self::store();
		$row   = $store->find( (int) $id );

		if ( ! $row ) {
			return array(
				'outcome' => 'not_found',
				'row'     => null,
			);
		}

		if ( ! isset( self::$handlers[ $row['type'] ] ) ) {
			return array(
				'outcome' => 'failed',
				'row'     => $row,
			);
		}

		if ( $manual ) {
			$store->update( (int) $row['id'], array( 'attempts' => 0 ) );
		}

		$result = call_user_func( self::$handlers[ $row['type'] ], $row );

		if ( self::HANDLER_MISSING === $result ) {
			$store->delete( (int) $row['id'] );
			Atria_Connector_Logger::info( sprintf( 'Sync queue: %s %s no longer exists, removed from the queue.', $row['type'], $row['reference'] ) );
			return array(
				'outcome' => 'removed',
				'row'     => null,
			);
		}

		if ( self::HANDLER_BUSY === $result ) {
			$store->update(
				(int) $row['id'],
				array(
					'attempts'      => (int) $row['attempts'],
					'next_retry_at' => self::format_time( time() + self::BUSY_DELAY ),
				)
			);
			return array(
				'outcome' => 'busy',
				'row'     => $store->find( (int) $row['id'] ),
			);
		}

		$after = $store->find( (int) $row['id'] );

		// Sent, or nothing left to send: the row is cleared.
		if ( self::HANDLER_FAILED !== $result ) {
			if ( $after ) {
				$store->delete( (int) $after['id'] );
			}
			return array(
				'outcome' => 'synced',
				'row'     => null,
			);
		}

		return array(
			'outcome' => 'failed',
			'row'     => $after,
		);
	}

	/**
	 * Send the rows that are due (the scheduled job).
	 *
	 * @since    2.1.0
	 * @return   int  Rows sent.
	 */
	public static function sweep() {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return 0;
		}

		$due = self::store()->due( self::format_time( time() ), self::SWEEP_LIMIT );

		foreach ( $due as $row ) {
			self::run( (int) $row['id'] );
		}

		return count( $due );
	}

	/**
	 * Keep the sweep scheduled (once, every SWEEP_INTERVAL).
	 *
	 * @since    2.1.0
	 */
	public static function schedule_sweep() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::SWEEP_HOOK, array(), self::SWEEP_GROUP ) ) {
			return;
		}

		as_schedule_recurring_action( time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, self::SWEEP_HOOK, array(), self::SWEEP_GROUP );
	}

	/**
	 * Remove the sweep schedule.
	 *
	 * @since    2.1.0
	 */
	public static function unschedule_sweep() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::SWEEP_HOOK, array(), self::SWEEP_GROUP );
		}
	}

	/**
	 * Whether an error is worth trying again by itself.
	 *
	 * @since    2.1.0
	 * @param    WP_Error $error  Error.
	 * @return   bool
	 */
	public static function is_retryable( WP_Error $error ) {
		$code = self::error_code( $error );

		// No response at all: a timeout, connection error, not connected, or no settings yet.
		if ( 0 === $code ) {
			return true;
		}

		return $code >= 500 || in_array( $code, self::RETRY_HTTP_CODES, true );
	}

	/**
	 * The HTTP status of an error, or 0 when there was no response.
	 *
	 * @since    2.1.0
	 * @param    WP_Error $error  Error.
	 * @return   int
	 */
	private static function error_code( WP_Error $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['response_code'] ) ? (int) $data['response_code'] : 0;
	}

	/**
	 * A timestamp as a UTC date-time for the table.
	 *
	 * @since    2.1.0
	 * @param    int $timestamp  Unix timestamp.
	 * @return   string
	 */
	private static function format_time( $timestamp ) {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}

/**
 * Where sync queue rows are kept.
 *
 * A row: id, item_key, type, object_id, reference, payload (array), status, attempts,
 * last_error, last_code, next_retry_at (UTC, or null), created_at and updated_at (UTC).
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */
interface Atria_Connector_Sync_Queue_Store {

	/**
	 * Get a row by id.
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public function find( $id );

	/**
	 * Get a row by its key.
	 *
	 * @param string $key Row key.
	 * @return array|null
	 */
	public function find_by_key( $key );

	/**
	 * Add a row.
	 *
	 * @param array $row Row without id.
	 * @return int The new id.
	 */
	public function insert( array $row );

	/**
	 * Change some columns of a row.
	 *
	 * @param int   $id   Row id.
	 * @param array $data Columns to change.
	 */
	public function update( $id, array $data );

	/**
	 * Remove a row.
	 *
	 * @param int $id Row id.
	 */
	public function delete( $id );

	/**
	 * Rows waiting to retry whose time has come, oldest first.
	 *
	 * @param string $now   UTC date-time.
	 * @param int    $limit Most rows.
	 * @return array[]
	 */
	public function due( $now, $limit );

	/**
	 * A page of rows, latest change first.
	 *
	 * @param array $args { status, type, search, limit, offset }; status, type and search are optional.
	 *                    search matches part of the reference or the last error, any case.
	 * @return array[]
	 */
	public function page( array $args );

	/**
	 * How many rows match.
	 *
	 * @param array $args { status, type, search }, all optional.
	 * @return int
	 */
	public function count( array $args );
}

/**
 * Sync queue rows in the {prefix}atria_connector_sync_queue table.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */
class Atria_Connector_Sync_Queue_DB_Store implements Atria_Connector_Sync_Queue_Store {

	/**
	 * Table version: change it with the columns, and the table is updated on the next load.
	 */
	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'sync_queue_db_version';

	/**
	 * The table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'atria_connector_sync_queue';
	}

	/**
	 * Create or update the table.
	 *
	 * @since    2.1.0
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				item_key varchar(191) NOT NULL,
				type varchar(20) NOT NULL,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reference varchar(191) NOT NULL DEFAULT '',
				payload longtext NULL,
				status varchar(20) NOT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				last_error text NULL,
				last_code smallint(5) unsigned NOT NULL DEFAULT 0,
				next_retry_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY item_key (item_key),
				KEY status_next (status, next_retry_at)
			) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Create or update the table when the stored version is older (e.g. after a plugin update).
	 *
	 * @since    2.1.0
	 */
	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Remove the table (on uninstall).
	 *
	 * @since    2.1.0
	 */
	public static function uninstall() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table name only.
		delete_option( self::DB_VERSION_OPTION );
	}

	public function find( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return $this->to_row( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ) );
	}

	public function find_by_key( $key ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return $this->to_row( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE item_key = %s", $key ), ARRAY_A ) );
	}

	public function insert( array $row ) {
		global $wpdb;
		$wpdb->insert( self::table(), $this->to_columns( $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		return (int) $wpdb->insert_id;
	}

	public function update( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::table(), $this->to_columns( $data ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	public function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
	}

	public function due( $now, $limit ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND next_retry_at <= %s ORDER BY next_retry_at ASC, id ASC LIMIT %d",
				Atria_Connector_Sync_Queue::STATUS_RETRYING,
				$now,
				$limit
			),
			ARRAY_A
		);
		return array_map( array( $this, 'to_row' ), (array) $rows );
	}

	public function page( array $args ) {
		global $wpdb;
		$table = self::table();
		list( $where, $values ) = $this->where( $args );
		$values[]               = (int) $args['limit'];
		$values[]               = (int) $args['offset'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Own table; $where is built from placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );
		return array_map( array( $this, 'to_row' ), (array) $rows );
	}

	public function count( array $args ) {
		global $wpdb;
		$table                  = self::table();
		list( $where, $values ) = $this->where( $args );
		$sql                    = "SELECT COUNT(*) FROM {$table} {$where}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Own table; $where is built from placeholders only.
		return (int) $wpdb->get_var( $values ? $wpdb->prepare( $sql, $values ) : $sql );
	}

	/**
	 * WHERE for the optional status and type filters, and the search.
	 *
	 * @param array $args { status, type, search }.
	 * @return array [ sql, values ].
	 */
	private function where( array $args ) {
		global $wpdb;

		$clauses = array();
		$values  = array();

		foreach ( array( 'status', 'type' ) as $column ) {
			if ( ! empty( $args[ $column ] ) ) {
				$clauses[] = "{$column} = %s";
				$values[]  = (string) $args[ $column ];
			}
		}

		// Search the reference (order number or email) and the last error.
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$like      = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$clauses[] = '(reference LIKE %s OR last_error LIKE %s)';
			$values[]  = $like;
			$values[]  = $like;
		}

		return array( $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '', $values );
	}

	/**
	 * A table row as a queue row: numbers as ints, the payload decoded.
	 *
	 * @param array|null $row Table row.
	 * @return array|null
	 */
	private function to_row( $row ) {
		if ( ! is_array( $row ) ) {
			return null;
		}

		foreach ( array( 'id', 'object_id', 'attempts', 'last_code' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		$payload        = json_decode( (string) $row['payload'], true );
		$row['payload'] = is_array( $payload ) ? $payload : array();

		return $row;
	}

	/**
	 * Queue row fields as table columns: the payload as JSON, only known columns.
	 *
	 * @param array $data Row fields.
	 * @return array
	 */
	private function to_columns( array $data ) {
		$columns = array( 'item_key', 'type', 'object_id', 'reference', 'payload', 'status', 'attempts', 'last_error', 'last_code', 'next_retry_at', 'created_at', 'updated_at' );
		$data    = array_intersect_key( $data, array_flip( $columns ) );

		if ( array_key_exists( 'payload', $data ) ) {
			$data['payload'] = wp_json_encode( $data['payload'] );
		}

		return $data;
	}
}
