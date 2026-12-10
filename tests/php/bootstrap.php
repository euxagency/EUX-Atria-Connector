<?php
/**
 * PHPUnit bootstrap: a small in-memory stand-in for WordPress and WooCommerce,
 * so the plugin classes run without a site, a database or the real API.
 *
 * Everything the fakes record lives on Fake_WP, and each test starts clean (see Test_Case::setUp).
 *
 * @package Atria_Connector
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Plugin constants, as atria-connector.php defines them.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ATRIA_CONNECTOR_VERSION', 'test' );
define( 'ATRIA_CONNECTOR_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'ATRIA_CONNECTOR_PLUGIN_URL', 'https://example.test/wp-content/plugins/atria-connector/' );
define( 'ATRIA_CONNECTOR_OPTION_PREFIX', 'atria_connector_' );
define( 'ATRIA_CONNECTOR_SUPABASE_URL', 'https://project.supabase.test' );
define( 'ATRIA_CONNECTOR_SUPABASE_PUBLISHABLE_KEY', 'sb_publishable_testkey' );

/**
 * What the fakes record, and what they return.
 */
class Fake_WP {
	/** @var array Options, by name. */
	public static $options = array();

	/** @var array Transients, by name. */
	public static $transients = array();

	/** @var array User meta, as [ user id ][ key ] => value. */
	public static $user_meta = array();

	/** @var array Responses wp_remote_* hands back in order: a response array or a WP_Error. */
	public static $responses = array();

	/** @var array Requests sent: { method, url, args }. */
	public static $requests = array();

	/** @var array Log entries: { level, message, source }. */
	public static $logs = array();

	/** @var array Action Scheduler calls: { fn, args }. */
	public static $scheduled = array();

	/** @var bool What as_has_scheduled_action() returns. */
	public static $has_scheduled = false;

	/** @var array Orders wc_get_order() can return, by id. */
	public static $orders = array();

	/** @var array Users whose loyalty cache was cleared. */
	public static $cleared_cache = array();

	/** @var bool What current_user_can() returns. */
	public static $can_manage = true;

	/** @var callable|null Called as each request is sent, e.g. to check what an order held at that moment. */
	public static $on_request = null;

	/** @var int[] User ids that exist (get_user_by). */
	public static $users = array();

	/** @var array Callbacks added with add_action, by hook. */
	public static $actions = array();

	/** @var string[] Hooks run with do_action. */
	public static $done_actions = array();

	/** @var array User ids by email (get_user_by( 'email' )). */
	public static $emails = array();

	/** @var array|null What the loyalty member lookup returns (null: not a member). */
	public static $member = array();

	public static function reset() {
		self::$on_request    = null;
		self::$users         = array();
		self::$actions       = array();
		self::$done_actions  = array();
		self::$emails        = array();
		self::$member        = array();
		self::$options       = array();
		self::$transients    = array();
		self::$user_meta     = array();
		self::$responses     = array();
		self::$requests      = array();
		self::$logs          = array();
		self::$scheduled     = array();
		self::$has_scheduled = false;
		self::$orders        = array();
		self::$cleared_cache = array();
		self::$can_manage    = true;
	}

	/**
	 * Queue an HTTP response for the next request.
	 *
	 * @param int   $code  HTTP status.
	 * @param mixed $body  Array (sent as JSON) or a raw string.
	 */
	public static function respond( $code, $body = array() ) {
		self::$responses[] = array(
			'response' => array( 'code' => $code ),
			'body'     => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	/** Queue a transport failure (e.g. a timeout) for the next request. */
	public static function fail_transport( $message = 'cURL error 28: Operation timed out' ) {
		self::$responses[] = new WP_Error( 'http_request_failed', $message );
	}

	/** Log messages at a level, or all of them. */
	public static function logged( $level = null ) {
		$entries = array_filter( self::$logs, fn( $e ) => null === $level || $e['level'] === $level );
		return array_values( array_map( fn( $e ) => $e['message'], $entries ) );
	}

	/** The JSON body of a request, decoded. */
	public static function request_body( $index ) {
		return json_decode( (string) ( self::$requests[ $index ]['args']['body'] ?? '' ), true );
	}

	private static function next_response() {
		if ( empty( self::$responses ) ) {
			throw new RuntimeException( 'An HTTP request was sent but no response was queued.' );
		}
		return array_shift( self::$responses );
	}

	public static function http( $method, $url, $args ) {
		self::$requests[] = array(
			'method' => $method,
			'url'    => $url,
			'args'   => $args,
		);
		if ( self::$on_request ) {
			call_user_func( self::$on_request, $method, $url, $args );
		}
		return self::next_response();
	}
}

/* ---------- WordPress classes ---------- */

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}

	public function add_data( $data ) {
		$this->data = is_array( $this->data ) && is_array( $data ) ? array_merge( $this->data, $data ) : $data;
	}
}

class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
	const DELETABLE = 'DELETE';
}

class WP_REST_Request implements ArrayAccess {
	private $params;
	private $headers;

	public function __construct( $params = array(), $headers = array() ) {
		$this->params  = $params;
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
	}

	// Header names in any case, as WP_REST_Request allows.
	public function get_header( $name ) {
		return $this->headers[ strtolower( $name ) ] ?? null;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}

	// The params stand in for the JSON body.
	public function get_json_params() {
		return $this->params;
	}

	public function get_body_params() {
		return array();
	}

	// URL params like $request['id'], as WP_REST_Request allows.
	public function offsetExists( $key ): bool {
		return isset( $this->params[ $key ] );
	}

	public function offsetGet( $key ): mixed {
		return $this->params[ $key ] ?? null;
	}

	public function offsetSet( $key, $value ): void {
		$this->params[ $key ] = $value;
	}

	public function offsetUnset( $key ): void {
		unset( $this->params[ $key ] );
	}
}

class WP_REST_Response {
	private $data;
	private $status;

	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}

	public function get_data() {
		return $this->data;
	}

	public function get_status() {
		return $this->status;
	}
}

/* ---------- WordPress functions ---------- */

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function untrailingslashit( $value ) {
	return rtrim( $value, '/\\' );
}

function absint( $value ) {
	return abs( (int) $value );
}

function rest_sanitize_boolean( $value ) {
	if ( is_string( $value ) ) {
		$value = strtolower( $value );
		if ( in_array( $value, array( 'false', '0', '' ), true ) ) {
			return false;
		}
	}
	return (bool) $value;
}

function sanitize_text_field( $text ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
}

function sanitize_email( $email ) {
	$email = trim( $email );
	return false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ? '' : $email;
}

function current_user_can( $capability ) {
	return Fake_WP::$can_manage;
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, Fake_WP::$options ) ? Fake_WP::$options[ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	Fake_WP::$options[ $name ] = $value;
	return true;
}

function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, Fake_WP::$options ) ) {
		return false;
	}
	Fake_WP::$options[ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	unset( Fake_WP::$options[ $name ] );
	return true;
}

function get_transient( $name ) {
	return Fake_WP::$transients[ $name ] ?? false;
}

function set_transient( $name, $value, $expiration = 0 ) {
	Fake_WP::$transients[ $name ] = $value;
	return true;
}

function delete_transient( $name ) {
	unset( Fake_WP::$transients[ $name ] );
	return true;
}

function update_user_meta( $user_id, $key, $value ) {
	Fake_WP::$user_meta[ $user_id ][ $key ] = $value;
	return true;
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	return Fake_WP::$user_meta[ $user_id ][ $key ] ?? '';
}

function delete_user_meta( $user_id, $key ) {
	unset( Fake_WP::$user_meta[ $user_id ][ $key ] );
	return true;
}

function get_user_by( $field, $value ) {
	if ( 'email' === $field ) {
		$id = Fake_WP::$emails[ strtolower( (string) $value ) ] ?? 0;
		return $id ? (object) array( 'ID' => $id, 'user_email' => $value ) : false;
	}
	if ( ! in_array( (int) $value, Fake_WP::$users, true ) ) {
		return false;
	}
	$email = array_search( (int) $value, Fake_WP::$emails, true );
	return (object) array( 'ID' => (int) $value, 'user_email' => false === $email ? '' : $email );
}

function email_exists( $email ) {
	return Fake_WP::$emails[ strtolower( (string) $email ) ] ?? false;
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
	return substr( bin2hex( random_bytes( $length ) ), 0, $length );
}

function rest_url( $path = '' ) {
	return 'https://example.test/wp-json/' . ltrim( $path, '/' );
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function get_edit_user_link( $user_id ) {
	return 'https://example.test/wp-admin/user-edit.php?user_id=' . (int) $user_id;
}

function get_current_user_id() {
	return 1;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	Fake_WP::$actions[ $hook ][] = $callback;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	Fake_WP::$actions[ $hook ][] = $callback;
}

function do_action( $hook, ...$args ) {
	Fake_WP::$done_actions[] = $hook;
}

function wp_generate_uuid4() {
	return 'uuid-' . count( Fake_WP::$transients );
}

function wp_remote_post( $url, $args = array() ) {
	return Fake_WP::http( 'POST', $url, $args );
}

function wp_remote_request( $url, $args = array() ) {
	return Fake_WP::http( $args['method'] ?? 'GET', $url, $args );
}

function wp_remote_retrieve_response_code( $response ) {
	return is_wp_error( $response ) ? '' : ( $response['response']['code'] ?? '' );
}

function wp_remote_retrieve_body( $response ) {
	return is_wp_error( $response ) ? '' : ( $response['body'] ?? '' );
}

/* ---------- Action Scheduler ---------- */

function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '' ) {
	Fake_WP::$scheduled[] = array( 'fn' => 'recurring', 'hook' => $hook, 'interval' => $interval, 'args' => $args );
}

function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	Fake_WP::$scheduled[] = array( 'fn' => 'unschedule', 'hook' => $hook, 'args' => $args );
}

function as_enqueue_async_action( $hook, $args = array(), $group = '' ) {
	Fake_WP::$scheduled[] = array( 'fn' => 'async', 'hook' => $hook, 'args' => $args );
}

function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
	return Fake_WP::$has_scheduled;
}

function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
	Fake_WP::$scheduled[] = array( 'fn' => 'single', 'hook' => $hook, 'args' => $args, 'delay' => $timestamp - time() );
}

/* ---------- WooCommerce ---------- */

class Fake_Logger {
	public function log( $level, $message, $context = array() ) {
		Fake_WP::$logs[] = array(
			'level'   => $level,
			'message' => $message,
			'source'  => $context['source'] ?? '',
			'context' => array_diff_key( $context, array( 'source' => true ) ),
		);
	}
}

function wc_get_logger() {
	return new Fake_Logger();
}

function wc_get_order( $order_id ) {
	return Fake_WP::$orders[ $order_id ] ?? false;
}

function wc_get_is_paid_statuses() {
	return array( 'processing', 'completed' );
}

/** An order line item: subtotal and subtotal tax are all the points maths reads. */
class Fake_Order_Item {
	private $subtotal;
	private $subtotal_tax;

	public function __construct( $subtotal, $subtotal_tax = 0 ) {
		$this->subtotal     = $subtotal;
		$this->subtotal_tax = $subtotal_tax;
	}

	public function get_subtotal() {
		return $this->subtotal;
	}

	public function get_subtotal_tax() {
		return $this->subtotal_tax;
	}
}

/** A WC_Order with meta, notes, items and discounts. */
class Fake_Order {
	public $meta  = array();
	public $notes = array();
	public $saves = 0;

	private $id;
	private $billing;
	private $customer_id;
	private $items;
	private $discount_total;
	private $discount_tax;

	public function __construct( $id, $args = array() ) {
		$this->id             = $id;
		$this->customer_id    = $args['customer_id'] ?? 0;
		$this->items          = $args['items'] ?? array();
		$this->discount_total = $args['discount_total'] ?? 0;
		$this->discount_tax   = $args['discount_tax'] ?? 0;
		$this->meta           = $args['meta'] ?? array();
		$this->billing        = $args['billing'] ?? array();
	}

	/** get_billing_first_name(), get_billing_phone() etc. from the billing args. */
	public function __call( $name, $arguments ) {
		if ( str_starts_with( $name, 'get_billing_' ) ) {
			return $this->billing[ substr( $name, strlen( 'get_billing_' ) ) ] ?? '';
		}
		throw new BadMethodCallException( $name );
	}

	public function get_id() {
		return $this->id;
	}

	public function get_order_number() {
		return (string) $this->id;
	}

	public function get_billing_email() {
		return $this->billing['email'] ?? 'jo@example.test';
	}

	public function get_edit_order_url() {
		return 'https://example.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id;
	}

	public function get_customer_id() {
		return $this->customer_id;
	}

	public function get_items() {
		return $this->items;
	}

	public function get_discount_total() {
		return $this->discount_total;
	}

	public function get_discount_tax() {
		return $this->discount_tax;
	}

	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}

	public function save() {
		++$this->saves;
	}
}

/** Stand-in for the loyalty members class: records whose cached balance was cleared. */
class Atria_Connector_Loyalty_Members {
	public static function clear_cache( $user_id ) {
		Fake_WP::$cleared_cache[] = $user_id;
	}

	/** @var int[] Users looked up. */
	public static $looked_up = array();

	/** @var int[] Users looked up with $fresh. */
	public static $fresh = array();

	public static function get( $user, $fresh = false ) {
		self::$looked_up[] = $user->ID;
		if ( $fresh ) {
			self::$fresh[] = $user->ID;
		}
		return Fake_WP::$member;
	}
}

/* ---------- The plugin classes under test ---------- */

require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-logger.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-meta.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-supabase.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-sync-queue.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-loyalty-log.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'includes/class-atria-connector-orders.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-public.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'public/class-atria-connector-loyalty-checkout.php';
require_once ATRIA_CONNECTOR_PLUGIN_DIR . 'admin/class-atria-connector-admin.php';

/**
 * The sync queue kept in memory, so tests don't need a database.
 * Behaves like the table: one row per key, due rows oldest first, pages latest change first.
 */
class Memory_Sync_Queue_Store implements Atria_Connector_Sync_Queue_Store {
	public $rows    = array();
	private $next_id = 1;

	public function find( $id ) {
		return $this->rows[ (int) $id ] ?? null;
	}

	public function find_by_key( $key ) {
		foreach ( $this->rows as $row ) {
			if ( $row['item_key'] === $key ) {
				return $row;
			}
		}
		return null;
	}

	public function insert( array $row ) {
		if ( $this->find_by_key( $row['item_key'] ) ) {
			throw new RuntimeException( 'Duplicate item_key ' . $row['item_key'] ); // The table's unique key.
		}
		$id                = $this->next_id++;
		$this->rows[ $id ] = array_merge( array( 'id' => $id ), $row );
		return $id;
	}

	public function update( $id, array $data ) {
		if ( isset( $this->rows[ (int) $id ] ) ) {
			$this->rows[ (int) $id ] = array_merge( $this->rows[ (int) $id ], $data );
		}
	}

	public function delete( $id ) {
		unset( $this->rows[ (int) $id ] );
	}

	public function due( $now, $limit ) {
		$due = array_filter(
			$this->rows,
			fn( $row ) => Atria_Connector_Sync_Queue::STATUS_RETRYING === $row['status'] && null !== $row['next_retry_at'] && $row['next_retry_at'] <= $now
		);
		usort( $due, fn( $a, $b ) => array( $a['next_retry_at'], $a['id'] ) <=> array( $b['next_retry_at'], $b['id'] ) );
		return array_slice( $due, 0, $limit );
	}

	public function page( array $args ) {
		$rows = $this->matching( $args );
		usort( $rows, fn( $a, $b ) => array( $b['updated_at'], $b['id'] ) <=> array( $a['updated_at'], $a['id'] ) );
		return array_slice( $rows, (int) $args['offset'], (int) $args['limit'] );
	}

	public function count( array $args ) {
		return count( $this->matching( $args ) );
	}

	private function matching( array $args ) {
		$search = isset( $args['search'] ) ? (string) $args['search'] : '';

		return array_values(
			array_filter(
				$this->rows,
				fn( $row ) => ( empty( $args['status'] ) || $row['status'] === $args['status'] )
					&& ( empty( $args['type'] ) || $row['type'] === $args['type'] )
					// Like the table's LIKE: part of the reference or last error, any case.
					&& ( '' === $search || false !== stripos( $row['reference'], $search ) || false !== stripos( (string) $row['last_error'], $search ) )
			)
		);
	}
}

/**
 * The loyalty log kept in memory. Behaves like the table: pages latest first (then newest id), tabs filter rows.
 */
class Memory_Loyalty_Log_Store implements Atria_Connector_Loyalty_Log_Store {
	public $rows    = array();
	private $next_id = 1;

	public function insert( array $row ) {
		$id                = $this->next_id++;
		$this->rows[ $id ] = array_merge( array( 'id' => $id ), $row );
		return $id;
	}

	public function page( array $args ) {
		$rows = $this->matching( $args );
		usort( $rows, fn( $a, $b ) => array( $b['created_at'], $b['id'] ) <=> array( $a['created_at'], $a['id'] ) );
		return array_slice( $rows, (int) $args['offset'], (int) $args['limit'] );
	}

	public function count( array $args ) {
		return count( $this->matching( $args ) );
	}

	public function earned_since( $user_id, $since ) {
		$rows = array_filter( $this->rows, fn( $row ) => $row['user_id'] === (int) $user_id && $row['created_at'] >= $since );
		return (int) array_sum( array_column( $rows, 'points_earned' ) );
	}

	private function matching( array $args ) {
		return array_values(
			array_filter(
				$this->rows,
				fn( $row ) => $row['user_id'] === (int) $args['user_id']
					&& ( Atria_Connector_Loyalty_Log::TAB_EARNED !== $args['tab'] || $row['points_earned'] > 0 )
					&& ( Atria_Connector_Loyalty_Log::TAB_REDEEMED !== $args['tab'] || $row['points_redeemed'] > 0 )
			)
		);
	}
}

require_once __DIR__ . '/Test_Case.php';
