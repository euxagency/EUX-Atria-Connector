<?php
/**
 * The admin-specific functionality of the plugin
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/admin
 */

/**
 * Settings page (React app) where the store signs in to Supabase, and the REST routes it calls.
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/admin
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Admin {

	const PAGE_SLUG               = 'atria-connector';
	const SYNC_ACTIVITY_PAGE_SLUG = 'atria-connector-sync-activity';
	const REST_NAMESPACE          = 'atria-connector/v1';

	/**
	 * Who can use the plugin: the admin menu, its pages, the REST routes the app calls and the loyalty log API.
	 * manage_woocommerce: store admins and shop managers.
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hook suffixes of the plugin pages, used to only load the app there.
	 *
	 * @since    2.0.0
	 * @var      string[]
	 */
	private $page_hooks = array();

	/**
	 * Register the admin hooks.
	 *
	 * @since    2.0.0
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Add the plugin pages to the admin menu: Settings (the top-level page) and Sync Activity.
	 *
	 * @since    2.0.0
	 */
	public function add_menu_page() {
		$this->page_hooks[] = add_menu_page(
			__( 'Atria Connector', 'atria-connector' ),
			__( 'Atria Connector', 'atria-connector' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' ),
			'dashicons-update',
			55
		);

		// Same slug as the top-level page, so the first submenu item is named "Settings".
		$this->page_hooks[] = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Settings', 'atria-connector' ),
			__( 'Settings', 'atria-connector' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);

		$this->page_hooks[] = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Sync Activity', 'atria-connector' ),
			__( 'Sync Activity', 'atria-connector' ),
			self::CAPABILITY,
			self::SYNC_ACTIVITY_PAGE_SLUG,
			array( $this, 'render_sync_activity_page' )
		);
	}

	/**
	 * Render the settings page: the connection and the bulk product sync.
	 *
	 * @since    2.0.0
	 */
	public function render_settings_page() {
		$this->render_app( 'settings' );
	}

	/**
	 * Render the sync activity dashboard.
	 *
	 * @since    2.0.0
	 */
	public function render_sync_activity_page() {
		$this->render_app( 'sync-activity' );
	}

	/**
	 * Render the React app container. The app picks the screen from data-page.
	 *
	 * @since    2.0.0
	 * @param    string $page  Screen to show: settings or sync-activity.
	 */
	private function render_app( $page ) {
		echo '<div class="wrap">';
		// WordPress and WooCommerce move their notices to just after this marker. Without it they go after the
		// first heading, which is inside our header card. The marker itself is hidden by WordPress.
		echo '<hr class="wp-header-end">';
		echo '<div id="atria-connector-admin-app" class="atria-connector-app" data-page="' . esc_attr( $page ) . '"></div>';
		echo '</div>';
	}

	/**
	 * Load the React app and its styles on the settings page only.
	 *
	 * @since    2.0.0
	 * @param    string $hook_suffix  The current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, $this->page_hooks, true ) ) {
			return;
		}

		$admin_url = ATRIA_CONNECTOR_PLUGIN_URL . 'admin/';

		wp_enqueue_style( 'atria-connector-admin', $admin_url . 'css/atria-connector-admin.css', array(), ATRIA_CONNECTOR_VERSION );
		wp_enqueue_style( 'atria-connector-admin-app', $admin_url . 'css/atria-connector-admin-app.css', array( 'wp-components' ), ATRIA_CONNECTOR_VERSION );

		wp_enqueue_script(
			'atria-connector-admin-app',
			$admin_url . 'js/atria-connector-admin-app.js',
			array( 'wp-element', 'wp-components', 'wp-i18n', 'wp-api-fetch' ),
			ATRIA_CONNECTOR_VERSION,
			true
		);
	}

	/**
	 * Register the REST routes the app calls.
	 *
	 * @since    2.0.0
	 */
	public function register_rest_routes() {
		$can_manage = function () {
			return current_user_can( self::CAPABILITY );
		};

		register_rest_route(
			self::REST_NAMESPACE,
			'/connection',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_connection' ),
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'connect' ),
					'permission_callback' => $can_manage,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/bulk-sync',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk_sync' ),
				'permission_callback' => $can_manage,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/logs',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_logs' ),
				'permission_callback' => $can_manage,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sync-queue',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sync_queue' ),
				'permission_callback' => $can_manage,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sync-queue/(?P<id>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry_sync_queue_item' ),
				'permission_callback' => $can_manage,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sync-queue/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_sync_queue_item' ),
				'permission_callback' => $can_manage,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sync-activity',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sync_activity' ),
				'permission_callback' => $can_manage,
			)
		);
	}

	/**
	 * Get the sync usage counts for the dashboard, live from the API.
	 *
	 * @since    2.0.0
	 * @return   WP_REST_Response|WP_Error
	 */
	public function get_sync_activity() {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return new WP_REST_Response(
				array(
					'success' => true,
					'data'    => array( 'connected' => false ),
				),
				200
			);
		}

		$account = Atria_Connector_Supabase::get_account();

		if ( is_wp_error( $account ) ) {
			return new WP_Error( 'atria_connector_usage_failed', $account->get_error_message(), array( 'status' => 502 ) );
		}

		$usage = isset( $account['sync_usage'] ) && is_array( $account['sync_usage'] ) ? $account['sync_usage'] : null;
		$daily = isset( $account['sync_usage_daily'] ) && is_array( $account['sync_usage_daily'] ) ? array_values( $account['sync_usage_daily'] ) : array();

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'connected'   => true,
					'environment' => Atria_Connector_Supabase::environment( $account ),
					'usage'       => $usage,
					'daily'       => $daily,
					'plans'       => Atria_Connector_Supabase::plans( $account ),
					'loyalty'     => ! empty( $account['loyalty_enabled'] ),
				),
			),
			200
		);
	}

	/**
	 * Start a bulk product sync from Atria with the chosen mode, batch size, skip, e-commerce filter and fields.
	 *
	 * @since    2.0.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response|WP_Error
	 */
	public function bulk_sync( WP_REST_Request $request ) {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'Connect the site before running a bulk sync.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		$mode = (string) $request->get_param( 'mode' );
		if ( ! in_array( $mode, Atria_Connector_Supabase::BULK_SYNC_MODES, true ) ) {
			return new WP_Error( 'atria_connector_bulk_sync_mode', __( 'Choose a sync mode.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		// Only the known fields.
		$fields = array_values( array_intersect( Atria_Connector_Supabase::BULK_SYNC_FIELDS, (array) $request->get_param( 'fields' ) ) );
		if ( empty( $fields ) ) {
			return new WP_Error( 'atria_connector_bulk_sync_fields', __( 'Turn on at least one field to sync.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		// Keep PHP running while Supabase works on the page (many hosts stop a request after 30 seconds).
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( Atria_Connector_Supabase::BULK_SYNC_TIMEOUT + 30 );
		}

		// Only products marked "Send to E-commerce" in Atria, unless turned off (on when not sent).
		$is_ecommerce = $request->get_param( 'is_ecommerce' );

		// Whether the sync may turn on WooCommerce stock management for products (off when not sent).
		$manage_stock = rest_sanitize_boolean( $request->get_param( 'manage_stock' ) );

		// Stock quantity is only synced while managing stock is allowed.
		if ( ! $manage_stock ) {
			$fields = array_values( array_diff( $fields, array( 'stock_quantity' ) ) );
		}

		$result = Atria_Connector_Supabase::bulk_sync(
			array(
				'mode'         => $mode,
				'batch_size'   => min( Atria_Connector_Supabase::BULK_SYNC_MAX_BATCH, max( 1, absint( $request->get_param( 'batch_size' ) ) ) ),
				'skip'         => absint( $request->get_param( 'skip' ) ),
				'is_ecommerce' => null === $is_ecommerce ? true : rest_sanitize_boolean( $is_ecommerce ),
				'manage_stock' => $manage_stock,
				'fields'       => $fields,
			)
		);

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'atria_connector_bulk_sync_failed', $result->get_error_message(), array( 'status' => 502 ) );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => $result,
			),
			200
		);
	}

	/**
	 * Get one page of the sync log for the dashboard: newest first, filtered by entity, status and action,
	 * and searched by reference and payload.
	 *
	 * @since    2.0.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response|WP_Error
	 */
	public function get_logs( WP_REST_Request $request ) {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return new WP_REST_Response(
				array(
					'success' => true,
					'data'    => array(
						'connected' => false,
						'logs'      => array(),
						'has_more'  => false,
					),
				),
				200
			);
		}

		$entity = (string) $request->get_param( 'entity' );
		$status = (string) $request->get_param( 'status' );
		$limit  = min( Atria_Connector_Supabase::LOGS_MAX_LIMIT - 1, max( 1, absint( $request->get_param( 'limit' ) ) ) );
		$offset = absint( $request->get_param( 'offset' ) );

		// Asks the API for one row more than the page, so the table knows whether there is a next page.
		$query = array(
			'limit'  => $limit + 1,
			'offset' => $offset,
		);
		if ( in_array( $entity, Atria_Connector_Supabase::LOG_ENTITIES, true ) ) {
			$query['entity'] = $entity;
		}
		if ( in_array( $status, Atria_Connector_Supabase::LOG_STATUSES, true ) ) {
			$query['status'] = $status;
		}

		// The action (create, update or points) is the API's "type" filter.
		$action = (string) $request->get_param( 'action' );
		if ( in_array( $action, Atria_Connector_Supabase::LOG_ACTIONS, true ) ) {
			$query['type'] = $action;
		}

		// Search the reference (e.g. customer email, order number, sku) and the payload.
		foreach ( array( 'reference', 'payload' ) as $search ) {
			$value = trim( sanitize_text_field( (string) $request->get_param( $search ) ) );
			if ( '' !== $value ) {
				$query[ $search ] = $value;
			}
		}

		$result = Atria_Connector_Supabase::get_logs( $query );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'atria_connector_logs_failed', $result->get_error_message(), array( 'status' => 502 ) );
		}

		$logs = isset( $result['logs'] ) && is_array( $result['logs'] ) ? array_values( $result['logs'] ) : array();

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'connected' => true,
					'logs'      => array_slice( $logs, 0, $limit ),
					'has_more'  => count( $logs ) > $limit,
				),
			),
			200
		);
	}

	/**
	 * Most sync queue rows per page, and most ids for "Retry all".
	 */
	const SYNC_QUEUE_MAX_LIMIT = 100;
	const SYNC_QUEUE_MAX_IDS   = 500;

	/**
	 * Get one page of the sync queue, with the total and the count per status.
	 * Filters by status and type, and searches the reference (order number or email) and the last error.
	 *
	 * @since    2.1.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response
	 */
	public function get_sync_queue( WP_REST_Request $request ) {
		$store  = Atria_Connector_Sync_Queue::store();
		$status = (string) $request->get_param( 'status' );
		$type   = (string) $request->get_param( 'type' );
		$filter = array(
			'status' => in_array( $status, Atria_Connector_Sync_Queue::STATUSES, true ) ? $status : '',
			'type'   => in_array( $type, Atria_Connector_Sync_Queue::TYPES, true ) ? $type : '',
			'search' => trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) ),
		);

		// With ids_only, the ids of every row (up to SYNC_QUEUE_MAX_IDS) for "Retry all".
		if ( rest_sanitize_boolean( $request->get_param( 'ids_only' ) ) ) {
			$rows = $store->page(
				array_merge(
					$filter,
					array(
						'limit'  => self::SYNC_QUEUE_MAX_IDS,
						'offset' => 0,
					)
				)
			);

			return new WP_REST_Response(
				array(
					'success' => true,
					'data'    => array( 'ids' => array_map( fn( $row ) => (int) $row['id'], $rows ) ),
				),
				200
			);
		}

		$limit  = min( self::SYNC_QUEUE_MAX_LIMIT, max( 1, absint( $request->get_param( 'limit' ) ) ) );
		$offset = absint( $request->get_param( 'offset' ) );
		$rows   = $store->page(
			array_merge(
				$filter,
				array(
					'limit'  => $limit,
					'offset' => $offset,
				)
			)
		);

		$counts = array();
		foreach ( Atria_Connector_Sync_Queue::STATUSES as $each ) {
			$counts[ $each ] = $store->count( array( 'status' => $each ) );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'items'  => array_map( array( $this, 'sync_queue_item' ), $rows ),
					'total'  => $store->count( $filter ),
					'counts' => $counts,
				),
			),
			200
		);
	}

	/**
	 * Send a sync queue row again now (a manual retry from the dashboard).
	 *
	 * @since    2.1.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response|WP_Error
	 */
	public function retry_sync_queue_item( WP_REST_Request $request ) {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return new WP_Error( 'atria_connector_not_connected', __( 'Connect the site before retrying.', 'atria-connector' ), array( 'status' => 400 ) );
		}

		// Keep PHP running while the API works on the transaction.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( Atria_Connector_Supabase::TRANSACTION_TIMEOUT + 30 );
		}

		$result = Atria_Connector_Sync_Queue::run( (int) $request['id'], true );

		if ( 'not_found' === $result['outcome'] ) {
			return new WP_Error( 'atria_connector_sync_queue_not_found', __( 'This item is no longer in the sync queue.', 'atria-connector' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'outcome' => $result['outcome'],
					'item'    => $result['row'] ? $this->sync_queue_item( $result['row'] ) : null,
				),
			),
			200
		);
	}

	/**
	 * Remove a sync queue row, so it is not sent again.
	 *
	 * @since    2.1.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response|WP_Error
	 */
	public function delete_sync_queue_item( WP_REST_Request $request ) {
		$store = Atria_Connector_Sync_Queue::store();
		$row   = $store->find( (int) $request['id'] );

		if ( ! $row ) {
			return new WP_Error( 'atria_connector_sync_queue_not_found', __( 'This item is no longer in the sync queue.', 'atria-connector' ), array( 'status' => 404 ) );
		}

		$store->delete( (int) $row['id'] );
		Atria_Connector_Logger::info( sprintf( 'Sync queue: %s %s removed by user #%d.', $row['type'], $row['reference'], get_current_user_id() ) );

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array( 'id' => (int) $row['id'] ),
			),
			200
		);
	}

	/**
	 * A sync queue row for the dashboard: times in ISO 8601 UTC, and a link to the order or user.
	 *
	 * @since    2.1.0
	 * @param    array $row  Sync queue row.
	 * @return   array
	 */
	private function sync_queue_item( $row ) {
		$iso = fn( $time ) => $time ? gmdate( 'c', strtotime( $time . ' UTC' ) ) : null;

		$edit_url = '';
		if ( Atria_Connector_Sync_Queue::TYPE_ORDER === $row['type'] ) {
			$order    = wc_get_order( (int) $row['object_id'] );
			$edit_url = $order ? $order->get_edit_order_url() : '';
		} elseif ( (int) $row['object_id'] > 0 ) {
			$edit_url = (string) get_edit_user_link( (int) $row['object_id'] );
		}

		return array(
			'id'            => (int) $row['id'],
			'type'          => $row['type'],
			'reference'     => $row['reference'],
			'status'        => $row['status'],
			'attempts'      => (int) $row['attempts'],
			'last_error'    => (string) $row['last_error'],
			'last_code'     => (int) $row['last_code'],
			'next_retry_at' => $iso( $row['next_retry_at'] ),
			'created_at'    => $iso( $row['created_at'] ),
			'updated_at'    => $iso( $row['updated_at'] ),
			'edit_url'      => $edit_url,
		);
	}

	/**
	 * Get the connection status.
	 *
	 * @since    2.0.0
	 * @return   WP_REST_Response
	 */
	public function get_connection() {
		return $this->connection_response();
	}

	/**
	 * Sign in to Supabase with the submitted credentials.
	 *
	 * @since    2.0.0
	 * @param    WP_REST_Request $request  The request object.
	 * @return   WP_REST_Response|WP_Error
	 */
	public function connect( WP_REST_Request $request ) {
		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$password = (string) $request->get_param( 'password' );

		if ( '' === $email || '' === $password ) {
			$message = __( 'Enter both an email and a password.', 'atria-connector' );
			return new WP_Error( 'atria_connector_missing_credentials', $message, array( 'status' => 400 ) );
		}

		$result = Atria_Connector_Supabase::sign_in( $email, $password );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		return $this->connection_response();
	}

	/**
	 * Return the Supabase connection response.
	 *
	 * @since    2.0.0
	 * @return   WP_REST_Response
	 */
	private function connection_response() {
		$connected = Atria_Connector_Supabase::is_connected();

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'connected'   => $connected,
					'email'       => (string) get_option( Atria_Connector_Supabase::EMAIL_OPTION, '' ),
					// Sandbox or production, from the stored store settings.
					'environment' => $connected ? Atria_Connector_Supabase::environment( Atria_Connector_Supabase::get_account_settings() ) : '',
				),
			),
			200
		);
	}
}
