<?php
/**
 * Supabase auth client.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Signs the store in to Supabase and keeps its refresh token.
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Supabase {

	const URL_OPTION           = ATRIA_CONNECTOR_OPTION_PREFIX . 'supabase_url';
	const KEY_OPTION           = ATRIA_CONNECTOR_OPTION_PREFIX . 'supabase_publishable_key';
	const REFRESH_TOKEN_OPTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'refresh_token';
	const ACCESS_TOKEN_OPTION  = ATRIA_CONNECTOR_OPTION_PREFIX . 'access_token';
	const EMAIL_OPTION         = ATRIA_CONNECTOR_OPTION_PREFIX . 'account_email';

	/**
	 * Action Scheduler hook and group for the token refresh.
	 */
	const REFRESH_HOOK     = ATRIA_CONNECTOR_OPTION_PREFIX . 'refresh_session';
	const REFRESH_GROUP    = 'atria-connector';
	const REFRESH_INTERVAL = 55 * MINUTE_IN_SECONDS;

	/**
	 * Seconds to wait for the transaction function, which waits on Atria.
	 */
	const TRANSACTION_TIMEOUT = 90;

	/**
	 * The store's account settings (from Supabase). Fetched when the store connects, and refreshed
	 * when Supabase reports a change (webhook, to be added).
	 */
	const SETTINGS_OPTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'account_settings';

	/**
	 * Transient set after a failed on-demand settings fetch.
	 */
	const SETTINGS_RETRY_WAIT = ATRIA_CONNECTOR_OPTION_PREFIX . 'account_settings_retry_wait';

	/**
	 * Account keys to exclude from keeping in the settings options.
	 */
	const SETTINGS_EXCLUDED_KEYS = array( 'id', 'woo_consumer_key', 'webhook_url' );

	/**
	 * Atria environments a store can be set to (the environment value in the account settings).
	 *
	 * @since    2.0.0
	 */
	const ENVIRONMENTS = array( 'sandbox', 'production' );

	/**
	 * Supabase function that runs a bulk product sync from Atria.
	 *
	 * @since    2.0.0
	 */
	const BULK_SYNC_PATH = 'functions/v1/products';

	/**
	 * Bulk sync modes: create new products only, update existing only, or both.
	 *
	 * @since    2.0.0
	 */
	const BULK_SYNC_MODES = array( 'create', 'update', 'create_update' );

	/**
	 * Product fields a bulk sync can write, in the order Supabase lists them.
	 *
	 * @since    2.0.0
	 */
	const BULK_SYNC_FIELDS = array(
		'name',
		'regular_price',
		'sale_price',
		'category',
		'tag',
		'short_description',
		'long_description',
		'country_of_origin',
		'ingredients',
		'storage',
		'image',
		'status',
		'stock_quantity',
		'_uom',
		'_unit_weight_in_kg',
	);

	/**
	 * Most products fetched from Atria per request.
	 *
	 * @since    2.0.0
	 */
	const BULK_SYNC_MAX_BATCH = 50;

	/**
	 * Supabase function that lists the sync log, newest first.
	 *
	 * @since    2.0.0
	 */
	const LOGS_PATH = 'functions/v1/logs';

	/**
	 * Sync log filters the API accepts.
	 *
	 * @since    2.0.0
	 */
	const LOG_ENTITIES = array( 'product', 'customer', 'order' );
	const LOG_STATUSES = array( 'success', 'failed', 'skipped' );

	/**
	 * Sync log actions the API filters by (its "type" filter). points: loyalty points sent to Atria.
	 *
	 * @since    2.1.0
	 */
	const LOG_ACTIONS = array( 'create', 'update', 'points' );

	/**
	 * Most sync log rows the API returns per request.
	 *
	 * @since    2.0.0
	 */
	const LOGS_MAX_LIMIT = 100;

	/**
	 * Seconds to wait for a bulk sync page. Supabase needs at least 60 seconds per page.
	 *
	 * @since    2.0.0
	 */
	const BULK_SYNC_TIMEOUT = 90;

	/**
	 * Sign in with email and password, and store the refresh token.
	 *
	 * @since    2.0.0
	 * @param    string $email     Store account email.
	 * @param    string $password  Store account password.
	 * @return   true|WP_Error
	 */
	public static function sign_in( $email, $password ) {
		$body = wp_json_encode(
			array(
				'email'    => $email,
				'password' => $password,
			)
		);

		$data = self::post_request( 'auth/v1/token?grant_type=password', $body );

		$stored = self::store_session( $data );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		update_option( self::EMAIL_OPTION, $email, false );
		self::schedule_refresh();

		// Fetch the store's settings on sign in (a new connection may be a different store).
		self::refresh_account_settings();

		return true;
	}

	/**
	 * Refresh the token session periodically.
	 *
	 * @since    2.0.0
	 * @return   true|WP_Error
	 */
	public static function refresh_session() {
		$refresh_token = (string) get_option( self::REFRESH_TOKEN_OPTION, '' );

		if ( '' === $refresh_token ) {
			self::unschedule_refresh();
			return new WP_Error( 'atria_connector_not_connected', __( 'No refresh token is stored.', 'atria-connector' ) );
		}

		$body = wp_json_encode( array( 'refresh_token' => $refresh_token ) );
		$data = self::post_request( 'auth/v1/token?grant_type=refresh_token', $body );

		$stored = self::store_session( $data );

		if ( is_wp_error( $stored ) ) {
			Atria_Connector_Logger::error( 'Token refresh failed: ' . $stored->get_error_message() );
		}

		return $stored;
	}

	/**
	 * Fetch the store's account config, live from the Supabase account function.
	 *
	 * @since    2.0.0
	 * @return   array|WP_Error
	 */
	public static function get_account() {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		return self::authorised_request( 'GET', 'functions/v1/account' );
	}

	/**
	 * Get the store's stored account settings.
	 *
	 * @since    2.0.0
	 * @return   array
	 */
	public static function get_account_settings() {
		$settings = get_option( self::SETTINGS_OPTION, array() );

        // Check if there's any setting stored.
		if ( is_array( $settings ) && ! empty( $settings ) ) {
			return $settings;
		}

        // Check if the store is connected, and if a recent fetch just failed.
		if ( ! self::is_connected() || get_transient( self::SETTINGS_RETRY_WAIT ) ) {
			return array();
		}

		$settings = self::refresh_account_settings();

		if ( is_wp_error( $settings ) ) {
			set_transient( self::SETTINGS_RETRY_WAIT, 1, 5 * MINUTE_IN_SECONDS );
			return array();
		}

		return $settings;
	}

	/**
	 * The billing plans from account settings ("price"), cheapest first as sent:
	 * e.g. { plan: "Starter", price: 99, events: "Up to 1,000 events" }.
	 *
	 * Each plan's event limit is its "limit" when sent, or else the number in its "events" text.
	 * The last plan has no limit (e.g. "Over 5,000 events").
	 * Returns none when a plan can't be read, so the page falls back to its own plans rather than
	 * placing the store in the wrong tier.
	 *
	 * @since    2.1.0
	 * @param    array $settings  Account settings (stored, or live from the API).
	 * @return   array[]  { key, name, price, events, limit (int, or null for the last plan) }.
	 */
	public static function plans( $settings ) {
		$rows = isset( $settings['price'] ) && is_array( $settings['price'] ) ? array_values( $settings['price'] ) : array();
		$last = count( $rows ) - 1;
		$plans = array();

		foreach ( $rows as $index => $row ) {
			$name   = is_array( $row ) && isset( $row['plan'] ) ? sanitize_text_field( (string) $row['plan'] ) : '';
			$events = is_array( $row ) && isset( $row['events'] ) ? sanitize_text_field( (string) $row['events'] ) : '';

			if ( '' === $name || ! isset( $row['price'] ) || ! is_numeric( $row['price'] ) ) {
				return array();
			}

			$limit = null;

			if ( $index < $last ) {
				if ( isset( $row['limit'] ) && is_numeric( $row['limit'] ) ) {
					$limit = (int) $row['limit'];
				} elseif ( preg_match( '/\d[\d,]*/', $events, $match ) ) {
					$limit = (int) str_replace( ',', '', $match[0] );
				}

				// Each limit must be above the one before it.
				$previous = $index > 0 ? $plans[ $index - 1 ]['limit'] : 0;
				if ( null === $limit || $limit <= $previous ) {
					return array();
				}
			}

			$plans[] = array(
				'key'    => strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $name ) ),
				'name'   => $name,
				'price'  => (float) $row['price'],
				'events' => $events,
				'limit'  => $limit,
			);
		}

		return $plans;
	}

	/**
	 * The Atria environment from account settings: sandbox, production, or '' when unknown.
	 *
	 * @since    2.0.0
	 * @param    array $settings  Account settings (stored, or live from the API).
	 * @return   string
	 */
	public static function environment( $settings ) {
		$environment = is_array( $settings ) && isset( $settings['environment'] ) && is_string( $settings['environment'] )
			? strtolower( trim( $settings['environment'] ) )
			: '';

		return in_array( $environment, self::ENVIRONMENTS, true ) ? $environment : '';
	}

	/**
	 * Fetch the account settings from Supabase and store them.
	 * Called on sign in, when no settings are stored yet, and (to be added) by the settings webhook.
	 *
	 * @since    2.0.0
	 * @return   array|WP_Error  The stored settings.
	 */
	public static function refresh_account_settings() {
		$account = self::get_account();

        // If the fetch was failed, keep the last stored settings.
		if ( is_wp_error( $account ) ) {
			Atria_Connector_Logger::error( 'Account settings refresh failed, keeping the last settings: ' . $account->get_error_message() );
			return $account;
		}

		$settings = array_diff_key( $account, array_flip( self::SETTINGS_EXCLUDED_KEYS ) );

		update_option( self::SETTINGS_OPTION, $settings, false );
		delete_transient( self::SETTINGS_RETRY_WAIT );

		Atria_Connector_Logger::info( 'Account settings refreshed.' );

		return $settings;
	}

	/**
     * Send an Woo order to Supabase.
	 *
	 * @since    2.0.0
	 * @param    int $order_id  Woo order id.
	 * @return   array|WP_Error  Decoded response, e.g. { source, order_id, customer_id, created, updated }.
	 */
	public static function send_order( $order_id ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		$body = wp_json_encode( array( 'order_id' => (int) $order_id ) );

		return self::authorised_request( 'POST', 'functions/v1/transaction', $body, self::TRANSACTION_TIMEOUT );
	}

	/**
	 * Send a loyalty form submission to Supabase, which creates or updates the Atria customer.
	 *
	 * @since    2.0.0
	 * @param    array $customer  Form fields: first_name, last_name, email, phone, company, address_1, address_2,
	 *                            city, state, postcode, date_of_birth (Y-m-d). Email is required.
	 * @return   array|WP_Error  Decoded response, e.g. { source, customer_id, created, updated }.
	 */
	public static function send_loyalty_form( $customer ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		$body = wp_json_encode( array( 'customer' => $customer ) );

		return self::authorised_request( 'POST', 'functions/v1/transaction', $body, self::TRANSACTION_TIMEOUT );
	}

	/**
	 * Start a bulk product sync from Atria.
	 *
	 * @since    2.0.0
	 * @param    array $args  { mode, batch_size, skip, is_ecommerce, manage_stock, fields }, already checked by the caller.
	 * @return   array|WP_Error  Decoded response.
	 */
	public static function bulk_sync( $args ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		$request = sprintf(
			'Bulk sync (mode %s, batch size %d, skip %d, e-commerce only %s, manage stock %s, fields %s)',
			$args['mode'],
			$args['batch_size'],
			$args['skip'],
			empty( $args['is_ecommerce'] ) ? 'no' : 'yes',
			empty( $args['manage_stock'] ) ? 'no' : 'yes',
			implode( ', ', $args['fields'] )
		);

		// What is sent, in every entry's context (collapsed under "Additional context" in the WC log viewer).
		$sent = array(
			'method' => 'POST',
			'url'    => self::endpoint_url( self::BULK_SYNC_PATH ),
			'body'   => $args,
		);

		Atria_Connector_Logger::info( $request . ' started.', array( 'request' => $sent ) );

		$started = microtime( true );
		$result  = self::authorised_request( 'POST', self::BULK_SYNC_PATH, wp_json_encode( $args ), self::BULK_SYNC_TIMEOUT );
		$seconds = round( microtime( true ) - $started, 1 );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();

			// No response code: the request didn't reach Supabase or timed out (e.g. a host time limit).
			Atria_Connector_Logger::error(
				sprintf( '%s failed after %ss: %s', $request, $seconds, $result->get_error_message() ),
				array(
					'request'       => $sent,
					'error_code'    => $result->get_error_code(),
					'response_code' => is_array( $data ) && isset( $data['response_code'] ) ? $data['response_code'] : null,
					'response'      => is_array( $data ) && isset( $data['body'] ) ? $data['body'] : null,
				)
			);
			return $result;
		}

		// The counts the plugin reads. When none are there, Supabase's response has changed shape.
		$missing = array_values( array_diff( array( 'fetched', 'created', 'updated', 'skipped', 'failed' ), array_keys( $result ) ) );

		if ( count( $missing ) > 0 ) {
			Atria_Connector_Logger::warning(
				sprintf( '%s: the response has no %s, so those show as 0. Check the response below.', $request, implode( ', ', $missing ) ),
				array(
					'request'  => $sent,
					'response' => $result,
				)
			);
		}

		// The response is 200 even when some items fail, so read failed and errors.
		$failed = isset( $result['failed'] ) ? (int) $result['failed'] : 0;
		$level  = $failed > 0 ? 'warning' : 'info';

		Atria_Connector_Logger::$level(
			sprintf(
				'%s finished in %ss: %d fetched, %d created, %d updated, %d skipped, %d failed.',
				$request,
				$seconds,
				isset( $result['fetched'] ) ? (int) $result['fetched'] : 0,
				isset( $result['created'] ) ? (int) $result['created'] : 0,
				isset( $result['updated'] ) ? (int) $result['updated'] : 0,
				isset( $result['skipped'] ) ? (int) $result['skipped'] : 0,
				$failed
			),
			array(
				'request'  => $sent,
				'response' => $result,
			)
		);

		return $result;
	}

	/**
	 * Get sync log rows, newest first.
	 *
	 * @since    2.0.0
	 * @param    array $query  Optional entity and status, plus limit and offset, already checked by the caller.
	 * @return   array|WP_Error  Decoded response: { logs, usage }.
	 */
	public static function get_logs( $query ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		// RFC 3986 encoding: a space is %20, not +.
		$path   = self::LOGS_PATH . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		$result = self::authorised_request( 'GET', $path );

		// The request and what came back, collapsed under "Additional context" in the WC log viewer.
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			Atria_Connector_Logger::error(
				sprintf( 'Sync log request failed: %s', $result->get_error_message() ),
				array(
					'request'       => array(
						'method' => 'GET',
						'path'   => $path,
						'query'  => $query,
					),
					'response_code' => is_array( $data ) && isset( $data['response_code'] ) ? $data['response_code'] : null,
					'response'      => is_array( $data ) && isset( $data['body'] ) ? $data['body'] : null,
				)
			);
		} else {
			Atria_Connector_Logger::info(
				sprintf( 'Sync log request returned %d rows.', isset( $result['logs'] ) && is_array( $result['logs'] ) ? count( $result['logs'] ) : 0 ),
				array(
					'request'  => array(
						'method' => 'GET',
						'path'   => $path,
						'query'  => $query,
					),
					'response' => $result,
				)
			);
		}

		return $result;
	}

	/**
	 * Look up a customer in Atria by email.
	 *
	 * @since    2.0.0
	 * @param    string $email  Customer email.
	 * @return   array|WP_Error  Decoded response: { id, barcode, allocation_points, redemption_points }.
	 *                           A WP_Error with response_code 404 when the email isn't in Atria.
	 */
	public static function lookup_customer( $email ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'The site is not connected.', 'atria-connector' ) );
		}

		// Built when sent, so a retry after a token refresh sends the new token.
		$body = function () use ( $email ) {
			return wp_json_encode(
				array(
					'email' => $email,
					'token' => (string) get_option( self::ACCESS_TOKEN_OPTION, '' ),
				)
			);
		};

		return self::authorised_request( 'POST', 'functions/v1/customer', $body );
	}

	/**
	 * Schedule the recurring token refresh, replacing any existing schedule.
	 *
	 * @since    2.0.0
	 */
	public static function schedule_refresh() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		self::unschedule_refresh();

		$first_run = time() + self::REFRESH_INTERVAL;
		as_schedule_recurring_action( $first_run, self::REFRESH_INTERVAL, self::REFRESH_HOOK, array(), self::REFRESH_GROUP );
	}

	/**
	 * Remove the recurring token refresh.
	 *
	 * @since    2.0.0
	 */
	public static function unschedule_refresh() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::REFRESH_HOOK, array(), self::REFRESH_GROUP );
		}
	}

	/**
	 * Store the tokens from a Supabase token response.
	 *
	 * @since    2.0.0
	 * @param    array|WP_Error $data  Decoded token response.
	 * @return   true|WP_Error
	 */
	private static function store_session( $data ) {
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( empty( $data['refresh_token'] ) || empty( $data['access_token'] ) ) {
			return new WP_Error( 'atria_connector_no_token', __( 'Supabase did not return a token.', 'atria-connector' ) );
		}

		update_option( self::REFRESH_TOKEN_OPTION, $data['refresh_token'], false );
		update_option( self::ACCESS_TOKEN_OPTION, $data['access_token'], false );

		return true;
	}

	/**
	 * Whether the site is connected to Supabase (if both the refresh and access tokens are stored).
	 *
	 * @since    2.0.0
	 * @return   bool
	 */
	public static function is_connected() {
		$refresh_token = (string) get_option( self::REFRESH_TOKEN_OPTION, '' );
		$access_token  = (string) get_option( self::ACCESS_TOKEN_OPTION, '' );

		return '' !== $refresh_token && '' !== $access_token;
	}

	/**
	 * Make a POST request to a Supabase endpoint and return the decoded JSON body.
	 *
	 * @since    2.0.0
	 * @param    string $path  Path after the project URL, e.g. auth/v1/token?grant_type=password.
	 * @param    string $body  JSON request body.
	 * @return   array|WP_Error
	 */
	private static function post_request( $path, $body ) {
		$response = wp_remote_post(
			self::endpoint_url( $path ),
			array(
				'timeout' => 20,
				'headers' => array(
					'apikey'       => self::api_key(),
					'Content-Type' => 'application/json',
				),
				'body'    => $body,
			)
		);

		return self::parse_response( $response, 'POST', $path );
	}

	/**
	 * Make a request to a Supabase endpoint as the signed in store and return the decoded JSON body.
	 *
	 * @since    2.0.0
	 * @param    string      $method   HTTP method.
	 * @param    string      $path     Path after the project URL, e.g. functions/v1/account.
	 * @param    string|callable|null $body     JSON request body, or a function returning it (called for each attempt).
	 * @param    int                  $timeout  Seconds to wait.
	 * @return   array|WP_Error
	 */
	private static function authorised_request( $method, $path, $body = null, $timeout = 20 ) {
		$response = self::send_authorised( $method, $path, $body, $timeout );

        // Refresh the session and try auth again if the access token has expired (401 error).
		if ( 401 === (int) wp_remote_retrieve_response_code( $response ) && ! is_wp_error( self::refresh_session() ) ) {
			$response = self::send_authorised( $method, $path, $body, $timeout );
		}

		return self::parse_response( $response, $method, $path );
	}

	/**
	 * Send a request with the stored access token.
	 *
	 * @since    2.0.0
	 * @param    string      $method   HTTP method.
	 * @param    string      $path     Path after the project URL.
	 * @param    string|callable|null $body     JSON request body, or a function returning it.
	 * @param    int                  $timeout  Seconds to wait.
	 * @return   array|WP_Error  Raw response from wp_remote_request().
	 */
	private static function send_authorised( $method, $path, $body, $timeout ) {
		if ( is_callable( $body ) ) {
			$body = call_user_func( $body );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'apikey'        => self::api_key(),
				'Authorization' => 'Bearer ' . (string) get_option( self::ACCESS_TOKEN_OPTION, '' ),
				'Content-Type'  => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = $body;
		}

		return wp_remote_request( self::endpoint_url( $path ), $args );
	}

	/**
	 * Build the full URL for a path on the Supabase project.
	 *
	 * @since    2.0.0
	 * @param    string $path  Path after the project URL.
	 * @return   string
	 */
	private static function endpoint_url( $path ) {
		$base_url = untrailingslashit( (string) get_option( self::URL_OPTION, ATRIA_CONNECTOR_SUPABASE_URL ) );

		return $base_url . '/' . ltrim( $path, '/' );
	}

	/**
	 * Get the Supabase publishable key.
	 *
	 * @since    2.0.0
	 * @return   string
	 */
	private static function api_key() {
		return (string) get_option( self::KEY_OPTION, ATRIA_CONNECTOR_SUPABASE_PUBLISHABLE_KEY );
	}

	/**
	 * Decode a Supabase response and log the outcome.
	 *
	 * @since    2.0.0
	 * @param    array|WP_Error $response  Response from wp_remote_request().
	 * @param    string         $method    HTTP method, for the log.
	 * @param    string         $path      Path after the project URL, for the log.
	 * @return   array|WP_Error
	 */
	private static function parse_response( $response, $method, $path ) {
		// Drop the query string, e.g. ?grant_type=password.
		$request = $method . ' ' . strtok( $path, '?' );

		if ( is_wp_error( $response ) ) {
			Atria_Connector_Logger::error( sprintf( 'Supabase %s failed: %s', $request, $response->get_error_message() ) );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( 200 > $code || 300 <= $code ) {
			$message    = self::error_message( $data, $code );
			$error_code = ! empty( $data['error_code'] ) ? $data['error_code'] : 'atria_connector_supabase_error';

			Atria_Connector_Logger::error( sprintf( 'Supabase %s returned %d: %s', $request, $code, $message ) );

			// The body is kept on the error (not logged here) so a caller can log it when the endpoint's body is safe to log.
			return new WP_Error(
				$error_code,
				$message,
				array(
					'response_code' => $code,
					'body'          => $data,
				)
			);
		}

		Atria_Connector_Logger::debug( sprintf( 'Supabase %s returned %d.', $request, $code ) );

		return $data;
	}

	/**
	 * Get error message from Supabase response.
	 * e.g.
	 *  { code: 400, error_code: "invalid_credentials", msg: "Invalid login credentials" }.
	 *
	 * @since    2.0.0
	 * @param    array $data  Decoded response body.
	 * @param    int   $code  HTTP status code.
	 * @return   string
	 */
	private static function error_message( $data, $code ) {
		foreach ( array( 'msg', 'error', 'message' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}

		/* translators: %d: HTTP status code. */
		return sprintf( __( 'Supabase request failed (HTTP %d).', 'atria-connector' ), $code );
	}
}
