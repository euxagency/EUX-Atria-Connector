<?php
/**
 * Loyalty log: the points history shown on the My Account Loyalty page.
 *
 * @link       http://eux.com.au
 * @since      2.1.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * A member's points history: a row each time points are earned or redeemed.
 * The balance on a row is the member's Atria balance after that row, or null when Atria couldn't be reached.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Log {

	/**
	 * Where a row came from.
	 */
	const SOURCE_API    = 'api';
	const SOURCE_IMPORT = 'import';

	/**
	 * The Loyalty page tabs.
	 */
	const TAB_ALL      = 'all';
	const TAB_EARNED   = 'earned';
	const TAB_REDEEMED = 'redeemed';
	const TABS         = array( self::TAB_ALL, self::TAB_EARNED, self::TAB_REDEEMED );

	/**
	 * The insert route, under Atria_Connector_Admin::REST_NAMESPACE.
	 */
	const REST_ROUTE = '/loyalty-logs';

	/**
	 * Longest activity text kept (the column is varchar(191)).
	 */
	const ACTIVITY_MAX_LENGTH = 191;

	/**
	 * Where rows are kept: the database table.
	 *
	 * @var Atria_Connector_Loyalty_Log_Store|null
	 */
	private static $store = null;

	/**
	 * Register the hooks: the insert route, and letting a WooCommerce REST API key sign in to it.
	 *
	 * @since    2.1.0
	 */
	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_filter( 'woocommerce_rest_is_request_to_rest_api', array( __CLASS__, 'allow_woocommerce_keys' ) );
	}

	/**
	 * The store rows are kept in.
	 *
	 * @since    2.1.0
	 * @return   Atria_Connector_Loyalty_Log_Store
	 */
	public static function store() {
		if ( null === self::$store ) {
			self::$store = new Atria_Connector_Loyalty_Log_DB_Store();
		}
		return self::$store;
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Adding rows.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Add the rows for points earned and/or redeemed: one row each, earned first.
	 * When both are given, the earned row's balance is before the redemption.
	 *
	 * @since    2.1.0
	 * @param    array $entry {
	 *     @type int         $user_id          The member.
	 *     @type string      $email            The member's email.
	 *     @type int         $order_id         Order id, or 0.
	 *     @type string      $earned_activity  Activity text for the earned row.
	 *     @type string      $redeemed_activity Activity text for the redeemed row.
	 *     @type int         $points_earned    Points earned (0 for none).
	 *     @type int         $points_redeemed  Points redeemed (0 for none).
	 *     @type int|null    $balance          Balance after both, or null when unknown.
	 *     @type string      $source           SOURCE_* value.
	 *     @type string|null $created_at       GMT "Y-m-d H:i:s", or null for now.
	 * }
	 * @return   array[]  The rows added.
	 */
	public static function add( array $entry ) {
		$earned     = max( 0, (int) ( $entry['points_earned'] ?? 0 ) );
		$redeemed   = max( 0, (int) ( $entry['points_redeemed'] ?? 0 ) );
		$balance    = isset( $entry['balance'] ) && null !== $entry['balance'] ? (int) $entry['balance'] : null;
		$created_at = ! empty( $entry['created_at'] ) ? (string) $entry['created_at'] : gmdate( 'Y-m-d H:i:s' );

		$base = array(
			'user_id'    => (int) $entry['user_id'],
			'order_id'   => ! empty( $entry['order_id'] ) ? (int) $entry['order_id'] : null,
			'email'      => (string) ( $entry['email'] ?? '' ),
			'source'     => (string) ( $entry['source'] ?? self::SOURCE_API ),
			'created_at' => $created_at,
		);

		$rows = array();

		if ( $earned > 0 ) {
			$rows[] = array_merge(
				$base,
				array(
					'activity'        => self::activity( $entry['earned_activity'] ?? '' ),
					'points_earned'   => $earned,
					'points_redeemed' => 0,
					// Before the redemption, when both happened together.
					'balance'         => null === $balance ? null : $balance + $redeemed,
				)
			);
		}

		if ( $redeemed > 0 ) {
			$rows[] = array_merge(
				$base,
				array(
					'activity'        => self::activity( $entry['redeemed_activity'] ?? '' ),
					'points_earned'   => 0,
					'points_redeemed' => $redeemed,
					'balance'         => $balance,
				)
			);
		}

		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['id'] = self::store()->insert( $row );
		}

		return $rows;
	}

	/**
	 * Add the member's existing Atria balance as one "Points imported from existing loyalty account" row,
	 * so their history starts from what they already had.
	 *
	 * Called after a signup, and when the Loyalty page shows a member.
	 *
	 * @since    2.1.0
	 * @param    int        $user_id  The member.
	 * @param    string     $email    The member's email.
	 * @param    array|null $member   From Atria_Connector_Loyalty_Members::get(), or null when not a member.
	 * @return   array[]  The row added, or none.
	 */
	public static function add_import( $user_id, $email, $member ) {
		$user_id = (int) $user_id;

		if ( $user_id <= 0 || ! is_array( $member ) || ! isset( $member['balance'] ) || null === $member['balance'] ) {
			return array();
		}

		// Done once per member.
		if ( 'yes' === get_user_meta( $user_id, Atria_Connector_Meta::USER_POINTS_IMPORTED, true ) ) {
			return array();
		}

		update_user_meta( $user_id, Atria_Connector_Meta::USER_POINTS_IMPORTED, 'yes' );

		$balance = (int) $member['balance'];

		// Nothing is added when the balance is 0, or when they already have rows.
		if ( 0 === $balance || self::count( $user_id, self::TAB_ALL ) > 0 ) {
			return array();
		}

		$activity = __( 'Points imported from existing loyalty account', 'atria-connector' );

		return self::add(
			array(
				'user_id'           => $user_id,
				'email'             => (string) $email,
				'earned_activity'   => $activity,
				'redeemed_activity' => $activity,
				// A negative balance (more redeemed than earned) shows as redeemed.
				'points_earned'     => $balance > 0 ? $balance : 0,
				'points_redeemed'   => $balance < 0 ? -$balance : 0,
				'balance'           => $balance,
				'source'            => self::SOURCE_IMPORT,
			)
		);
	}

	/**
	 * Activity text: plain, trimmed and short enough for the column.
	 *
	 * @param string $text Activity.
	 * @return string
	 */
	private static function activity( $text ) {
		$text = sanitize_text_field( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::ACTIVITY_MAX_LENGTH ) : substr( $text, 0, self::ACTIVITY_MAX_LENGTH );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Reading rows.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * A page of a member's rows, latest first.
	 *
	 * @since    2.1.0
	 * @param    int    $user_id  The member.
	 * @param    string $tab      TAB_* value.
	 * @param    int    $limit    Rows per page.
	 * @param    int    $offset   Rows to skip.
	 * @return   array[]
	 */
	public static function page( $user_id, $tab, $limit, $offset ) {
		return self::store()->page(
			array(
				'user_id' => (int) $user_id,
				'tab'     => self::tab( $tab ),
				'limit'   => max( 1, (int) $limit ),
				'offset'  => max( 0, (int) $offset ),
			)
		);
	}

	/**
	 * How many rows a member has on a tab.
	 *
	 * @since    2.1.0
	 * @param    int    $user_id  The member.
	 * @param    string $tab      TAB_* value.
	 * @return   int
	 */
	public static function count( $user_id, $tab ) {
		return self::store()->count(
			array(
				'user_id' => (int) $user_id,
				'tab'     => self::tab( $tab ),
			)
		);
	}

	/**
	 * Points a member earned since a time.
	 *
	 * @since    2.1.0
	 * @param    int    $user_id  The member.
	 * @param    string $since    GMT "Y-m-d H:i:s".
	 * @return   int
	 */
	public static function earned_since( $user_id, $since ) {
		return self::store()->earned_since( (int) $user_id, (string) $since );
	}

	/**
	 * A known tab, or "all".
	 *
	 * @since    2.1.0
	 * @param    mixed $tab  Tab.
	 * @return   string
	 */
	public static function tab( $tab ) {
		return in_array( $tab, self::TABS, true ) ? $tab : self::TAB_ALL;
	}

	/*
	 *--------------------------------------------------------------------------------
	 * The program: earn and reward ratio.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * The store's earn and reward ratio, from the account settings.
	 *
	 * @since    2.1.0
	 * @param    array $settings  The store's account settings.
	 * @return   array { earn_amount, earn_points, redeem_points, redeem_reward, whole_rewards_only }
	 */
	public static function program( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();

		return array(
			'earn_amount'        => max( 0.0, (float) ( $settings['earn_amount'] ?? 0 ) ),
			'earn_points'        => max( 0, (int) ( $settings['earn_points'] ?? 0 ) ),
			'redeem_points'      => max( 0, (int) ( $settings['redeem_points'] ?? 0 ) ),
			'redeem_reward'      => max( 0.0, (float) ( $settings['redeem_reward'] ?? 0 ) ),
			'whole_rewards_only' => ! empty( $settings['whole_rewards_only'] ),
		);
	}

	/**
	 * What a balance is worth: whole rewards only, or each point's share of a reward
	 * (rounded down to the cent, as at checkout).
	 *
	 * @since    2.1.0
	 * @param    int   $balance  Points.
	 * @param    array $program  From program().
	 * @param    int   $decimals Price decimals.
	 * @return   float
	 */
	public static function worth( $balance, array $program, $decimals = 2 ) {
		$balance = (int) $balance;

		if ( $balance <= 0 || $program['redeem_points'] <= 0 || $program['redeem_reward'] <= 0 ) {
			return 0.0;
		}

		if ( $program['whole_rewards_only'] ) {
			return round( floor( $balance / $program['redeem_points'] ) * $program['redeem_reward'], $decimals );
		}

		$factor = pow( 10, $decimals );
		return floor( round( $balance * $program['redeem_reward'] / $program['redeem_points'] * $factor, 6 ) ) / $factor;
	}

	/**
	 * Points still needed for the next reward: 0 when the balance is a whole number of rewards
	 * (and not empty), null when the store has no reward set.
	 *
	 * @since    2.1.0
	 * @param    int   $balance  Points.
	 * @param    array $program  From program().
	 * @return   int|null
	 */
	public static function points_to_next( $balance, array $program ) {
		if ( $program['redeem_points'] <= 0 || $program['redeem_reward'] <= 0 ) {
			return null;
		}

		$balance = max( 0, (int) $balance );

		if ( 0 === $balance ) {
			return $program['redeem_points'];
		}

		$left = $balance % $program['redeem_points'];
		return 0 === $left ? 0 : $program['redeem_points'] - $left;
	}

	/*
	 *--------------------------------------------------------------------------------
	 * REST API.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Register the insert route.
	 *
	 * @since    2.1.0
	 */
	public static function register_rest_routes() {
		register_rest_route(
			Atria_Connector_Admin::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_from_request' ),
				'permission_callback' => array( __CLASS__, 'can_create' ),
			)
		);
	}

	/**
	 * Let Supabase use a WooCommerce REST API key (consumer key + secret) on our loyalty log API.
	 *
	 * @since    2.1.0
	 * @param    bool $is_woocommerce_request  WooCommerce's own answer: true for its own routes.
	 * @return   bool  True when WooCommerce should check the API key on this request.
	 */
	public static function allow_woocommerce_keys( $is_woocommerce_request ) {
        // WooCommerce checks API on its own routes (it also checks the key has write access, because the request is a POST).
        // Already a WooCommerce route (yes), or there's no url to check (keep WooCommerce's answer).
		if ( $is_woocommerce_request || empty( $_SERVER['REQUEST_URI'] ) ) {
			return (bool) $is_woocommerce_request;
		}

		// The url that was called.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, never output or stored.
		$uri = urldecode( wp_unslash( $_SERVER['REQUEST_URI'] ) );

		// Our route: "atria-connector/v1" + "/loyalty-logs".
		$route = Atria_Connector_Admin::REST_NAMESPACE . self::REST_ROUTE;

		// Return yes only when the url names exactly our route, so the key can't be used anywhere else.
		return 1 === preg_match( '#/' . preg_quote( $route, '#' ) . '/?(\?|$|&)#', $uri );
	}

	/**
	 * Who can add rows: the user the WooCommerce REST API key belongs to, when they can manage WooCommerce.
	 *
	 * @since    2.1.0
	 * @return   bool
	 */
	public static function can_create() {
		return current_user_can( Atria_Connector_Admin::CAPABILITY );
	}

	/**
	 * Add rows from the REST API, and log the body exactly as it was sent, whether it was accepted or not.
	 *
	 * Body (JSON): email (required), points_earned and/or points_redeemed (at least one above 0),
	 * activity, balance (after both; looked up in Atria when left out), order_id, created_at (ISO 8601).
	 *
	 * @since    2.1.0
	 * @param    WP_REST_Request $request  Request.
	 * @return   WP_REST_Response|WP_Error
	 */
	public static function create_from_request( $request ) {
		$result = self::create( $request );
		$sent   = array( 'request' => self::request_body( $request ) );

		if ( is_wp_error( $result ) ) {
			Atria_Connector_Logger::warning( 'Loyalty log API request refused: ' . $result->get_error_message(), $sent );
		} else {
			Atria_Connector_Logger::info( sprintf( 'Loyalty log API request: %d row(s) added.', count( $result->get_data()['data']['logs'] ) ), $sent );
		}

		return $result;
	}

	/**
	 * The request body as it was sent: the JSON, or form fields when it wasn't JSON.
	 *
	 * @since    2.1.0
	 * @param    WP_REST_Request $request  Request.
	 * @return   array
	 */
	private static function request_body( $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : (array) $request->get_body_params();
	}

	/**
	 * Check the request and add its rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function create( $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );

		if ( '' === $email ) {
			return new WP_Error( 'atria_connector_invalid_email', __( 'A valid email is required.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		$points = array();

		foreach ( array( 'points_earned', 'points_redeemed' ) as $key ) {
			$value = $request->get_param( $key );

			if ( null === $value || '' === $value ) {
				$points[ $key ] = 0;
				continue;
			}

			if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 ) { // phpcs:ignore Universal.Operators.StrictComparisons -- "40" and 40 are both whole numbers.
				/* translators: %s: field name. */
				return new WP_Error( 'atria_connector_invalid_points', sprintf( __( '%s must be a whole number, 0 or more.', 'atria-connector' ), $key ), array( 'status' => 400 ) );
			}

			$points[ $key ] = (int) $value;
		}

		if ( 0 === $points['points_earned'] && 0 === $points['points_redeemed'] ) {
			return new WP_Error( 'atria_connector_no_points', __( 'points_earned or points_redeemed must be more than 0.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		$balance = $request->get_param( 'balance' );

		if ( null !== $balance && '' !== $balance && ( ! is_numeric( $balance ) || (int) $balance != $balance ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- As above.
			return new WP_Error( 'atria_connector_invalid_balance', __( 'balance must be a whole number.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		$created_at = null;
		$time       = (string) $request->get_param( 'created_at' );

		if ( '' !== $time ) {
			$timestamp = strtotime( $time );

			if ( false === $timestamp ) {
				return new WP_Error( 'atria_connector_invalid_date', __( 'created_at must be a date and time, e.g. 2026-11-25T10:30:00+10:00.', 'atria-connector' ), array( 'status' => 400 ) );
			}

			$created_at = gmdate( 'Y-m-d H:i:s', $timestamp );
		}

		$user = get_user_by( 'email', $email );

		if ( ! $user ) {
			return new WP_Error( 'atria_connector_customer_not_found', __( 'No customer account has this email.', 'atria-connector' ), array( 'status' => 404 ) );
		}

		// The member's balance changed in Atria: look it up again next time.
		Atria_Connector_Loyalty_Members::clear_cache( $user->ID );

		if ( null === $balance || '' === $balance ) {
			$member  = Atria_Connector_Loyalty_Members::get( $user, true ); // Not the saved points: Supabase may not have updated them yet.
			$balance = is_array( $member ) && isset( $member['balance'] ) ? $member['balance'] : null;
		}

		$activity = (string) $request->get_param( 'activity' );

		$rows = self::add(
			array(
				'user_id'           => $user->ID,
				'email'             => $email,
				'order_id'          => absint( $request->get_param( 'order_id' ) ),
				'earned_activity'   => '' !== trim( $activity ) ? $activity : __( 'Points earned', 'atria-connector' ),
				'redeemed_activity' => '' !== trim( $activity ) ? $activity : __( 'Points redeemed', 'atria-connector' ),
				'points_earned'     => $points['points_earned'],
				'points_redeemed'   => $points['points_redeemed'],
				'balance'           => $balance,
				'source'            => self::SOURCE_API,
				'created_at'        => $created_at,
			)
		);

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array( 'logs' => $rows ),
			),
			201
		);
	}
}

/**
 * Where loyalty log rows are kept.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */
interface Atria_Connector_Loyalty_Log_Store {

	/**
	 * Add a row.
	 *
	 * @param array $row Row fields.
	 * @return int The new row id.
	 */
	public function insert( array $row );

	/**
	 * A page of a member's rows, latest first.
	 *
	 * @param array $args { user_id, tab, limit, offset }.
	 * @return array[]
	 */
	public function page( array $args );

	/**
	 * How many rows a member has on a tab.
	 *
	 * @param array $args { user_id, tab }.
	 * @return int
	 */
	public function count( array $args );

	/**
	 * Points a member earned since a time.
	 *
	 * @param int    $user_id The member.
	 * @param string $since   GMT "Y-m-d H:i:s".
	 * @return int
	 */
	public function earned_since( $user_id, $since );
}

/**
 * Loyalty log rows in the {prefix}atria_connector_loyalty_logs table.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */
class Atria_Connector_Loyalty_Log_DB_Store implements Atria_Connector_Loyalty_Log_Store {

	/**
	 * Table version: change it with the columns, and the table is updated on the next load.
	 */
	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_logs_db_version';

	/**
	 * The table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'atria_connector_loyalty_logs';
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
				user_id bigint(20) unsigned NOT NULL,
				order_id bigint(20) unsigned NULL,
				email varchar(100) NOT NULL DEFAULT '',
				activity varchar(191) NOT NULL DEFAULT '',
				points_earned int(10) unsigned NOT NULL DEFAULT 0,
				points_redeemed int(10) unsigned NOT NULL DEFAULT 0,
				balance int(11) NULL,
				source varchar(20) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY user_created (user_id, created_at),
				KEY order_id (order_id)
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

	public function insert( array $row ) {
		global $wpdb;

		$columns = array( 'user_id', 'order_id', 'email', 'activity', 'points_earned', 'points_redeemed', 'balance', 'source', 'created_at' );
		$row     = array_intersect_key( $row, array_flip( $columns ) );

		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
		return (int) $wpdb->insert_id;
	}

	public function page( array $args ) {
		global $wpdb;
		$table                  = self::table();
		list( $where, $values ) = $this->where( $args );
		$values[]               = (int) $args['limit'];
		$values[]               = (int) $args['offset'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Own table; $where is built from placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A );
		return array_map( array( $this, 'to_row' ), (array) $rows );
	}

	public function count( array $args ) {
		global $wpdb;
		$table                  = self::table();
		list( $where, $values ) = $this->where( $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Own table; $where is built from placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $values ) );
	}

	public function earned_since( $user_id, $since ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(points_earned), 0) FROM {$table} WHERE user_id = %d AND created_at >= %s", $user_id, $since ) );
	}

	/**
	 * WHERE for the member and the tab.
	 *
	 * @param array $args { user_id, tab }.
	 * @return array [ sql, values ].
	 */
	private function where( array $args ) {
		$sql = 'WHERE user_id = %d';

		if ( Atria_Connector_Loyalty_Log::TAB_EARNED === $args['tab'] ) {
			$sql .= ' AND points_earned > 0';
		} elseif ( Atria_Connector_Loyalty_Log::TAB_REDEEMED === $args['tab'] ) {
			$sql .= ' AND points_redeemed > 0';
		}

		return array( $sql, array( (int) $args['user_id'] ) );
	}

	/**
	 * A table row with numbers as ints (order id and balance can be null).
	 *
	 * @param array $row Table row.
	 * @return array
	 */
	private function to_row( $row ) {
		foreach ( array( 'id', 'user_id', 'points_earned', 'points_redeemed' ) as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		foreach ( array( 'order_id', 'balance' ) as $column ) {
			$row[ $column ] = null === $row[ $column ] ? null : (int) $row[ $column ];
		}
		return $row;
	}
}
