<?php
/**
 * The public loyalty form.
 *
 * @link       http://eux.com.au
 * @since      1.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 */

/**
 * Loyalty signup form and member view.
 * Logged-in members see their barcode and points balance (looked up in Atria). Everyone else sees the form.
 *
 * Filters:
 *   atria_connector_loyalty_form_fields          ( array $fields )                    Add, remove or change form fields.
 *   atria_connector_loyalty_form_data            ( array $customer, int $user_id )    Change the customer data before it is sent.
 *   atria_connector_loyalty_template             ( string $path, string $name, array $args ) Override a template path.
 *
 * Actions:
 *   atria_connector_loyalty_signed_up            ( array $result, array $customer, int $user_id ) After a successful submission.
 *
 * @since      1.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Public {

	/**
	 * My Account endpoint slug.
	 */
	const ENDPOINT = 'loyalty';

	/**
	 * Option for the plugin version the rewrite rules were last flushed for.
	 */
	const REWRITE_VERSION_OPTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'rewrite_version';

	/**
	 * Shortcode tag.
	 */
	const SHORTCODE = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_form';

	/**
	 * Form nonce, submit, honeypot and AJAX names.
	 */
	const NONCE_ACTION   = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_signup';
	const NONCE_FIELD    = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_nonce';
	const SUBMIT_FIELD   = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_submit';
	const HONEYPOT_FIELD = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_website';
	const AJAX_ACTION    = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_signup';

	/**
	 * Prefix for the form field names.
	 */
	const FIELD_PREFIX = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_';

	/**
	 * Guest signups allowed per IP per hour.
	 */
	const RATE_LIMIT = 5;

	/**
	 * Background signup sync: Action Scheduler hook and group, and the transient holding the submitted data.
	 */
	const SYNC_HOOK        = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_sync';
	const SYNC_GROUP       = 'atria-connector';
	const SYNC_DATA_PREFIX = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_sync_';
	const SYNC_DATA_TTL    = DAY_IN_SECONDS;

	/**
	 * How long a logged-in customer sees "setting up your membership".
     * For rare cases AS isn't running or the job never finishes:
     *     So it's not stuck forever.
	 */
	const PENDING_TTL = HOUR_IN_SECONDS;

	/**
	 * URL query vars for the points history tab and page.
	 */
	const LOG_TAB_VAR  = ATRIA_CONNECTOR_OPTION_PREFIX . 'activity';
	const LOG_PAGE_VAR = ATRIA_CONNECTOR_OPTION_PREFIX . 'activity_page';

	/**
	 * Submitted values, to re-fill the form after a failed (non AJAX) submission.
	 *
	 * @since    1.0.0
	 * @var      array|null
	 */
	private $submitted_values = null;

	/**
	 * Register the hooks.
	 *
	 * @since    1.0.0
	 */
	public function register_hooks() {
		// My Account tab.
		add_action( 'init', array( $this, 'register_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'endpoint_title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render_account_page' ) );

		// Shortcode.
		add_action( 'init', array( $this, 'register_shortcode' ) );

		// Submissions: normal post (non AJAX).
		add_action( 'template_redirect', array( $this, 'handle_form_submit' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax_submit' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'handle_ajax_submit' ) );

		// Background sync of a submission to Supabase.
		add_action( self::SYNC_HOOK, array( $this, 'sync_signup' ), 10, 2 );

		// Sign-ups that failed to send are kept in the sync queue and sent again through here.
		Atria_Connector_Sync_Queue::register_handler( Atria_Connector_Sync_Queue::TYPE_CUSTOMER, array( $this, 'retry_from_queue' ) );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * My Account tab and shortcode.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Register the loyalty endpoint.
	 *
	 * @since    1.0.0
	 */
	public function register_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );

		// Flush once per plugin version.
		if ( get_option( self::REWRITE_VERSION_OPTION ) !== ATRIA_CONNECTOR_VERSION ) {
			flush_rewrite_rules( false );
			update_option( self::REWRITE_VERSION_OPTION, ATRIA_CONNECTOR_VERSION );
		}
	}

	/**
	 * Add the loyalty query var to WC's list.
	 *
	 * @since    1.0.0
	 * @param    array $query_vars  Woocommerce query vars.
	 * @return   array
	 */
	public function add_query_var( $query_vars ) {
		$query_vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $query_vars;
	}

	/**
	 * Add the Loyalty tab to the My Account menu (before logout).
	 *
	 * @since    1.0.0
	 * @param    array $items  Menu items.
	 * @return   array
	 */
	public function add_menu_item( $items ) {
		if ( ! $this->is_loyalty_enabled() ) {
			return $items;
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : null;
		unset( $items['customer-logout'] );

		$items[ self::ENDPOINT ] = __( 'Loyalty', 'atria-connector' );

		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Loyalty endpoint page title.
	 *
	 * @since    1.0.0
	 * @return   string
	 */
	public function endpoint_title() {
		return __( 'Loyalty', 'atria-connector' );
	}

	/**
	 * Render the My Account Loyalty tab.
	 *
	 * @since    1.0.0
	 */
	public function render_account_page() {
		echo $this->get_form_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
	}

	/**
	 * Register the form shortcode.
	 *
	 * @since    1.0.0
	 */
	public function register_shortcode() {
		add_shortcode( self::SHORTCODE, array( $this, 'get_form_html' ) );
	}

	/**
	 * Get the loyalty HTML: "setting up" while a signup syncs, the member view for a logged-in member,
	 * otherwise the form (or a log in prompt when guests can't sign up).
	 *
	 * @since    1.0.0
	 * @return   string
	 */
	public function get_form_html() {
		if ( ! $this->is_loyalty_enabled() ) {
			return '';
		}

		$user = wp_get_current_user();

		if ( $user->exists() ) {
			if ( $this->is_signup_pending( $user->ID ) ) {
				$this->enqueue_styles();
				return $this->get_template_html( 'pending' );
			}

			$member = Atria_Connector_Loyalty_Members::get( $user );

			if ( null !== $member ) {
				return $this->get_member_html( $user, $member );
			}
		} elseif ( ! $this->allow_guest_signups() ) {
			return $this->get_template_html( 'login-required', array( 'login_url' => wc_get_page_permalink( 'myaccount' ) ) );
		}

		$this->enqueue_assets();

		return $this->get_template_html(
			'signup-form',
			array(
				'fields'         => $this->get_form_fields(),
				'values'         => $this->get_form_values(),
				'field_prefix'   => self::FIELD_PREFIX,
				'nonce_action'   => self::NONCE_ACTION,
				'nonce_field'    => self::NONCE_FIELD,
				'submit_field'   => self::SUBMIT_FIELD,
				'honeypot_field' => self::HONEYPOT_FIELD,
			)
		);
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Form fields and values.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * The form fields, in woocommerce_form_field() format, keyed by the Supabase customer field name.
	 *
	 * @since    1.0.0
	 * @return   array
	 */
	private function get_form_fields() {
		$fields = array(
			'first_name'    => array(
				'type'         => 'text',
				'label'        => __( 'First name', 'atria-connector' ),
				'required'     => true,
				'class'        => array( 'form-row-first' ),
				'autocomplete' => 'given-name',
			),
			'last_name'     => array(
				'type'         => 'text',
				'label'        => __( 'Last name', 'atria-connector' ),
				'required'     => true,
				'class'        => array( 'form-row-last' ),
				'autocomplete' => 'family-name',
			),
			'email'         => array(
				'type'              => 'email',
				'label'             => __( 'Email address', 'atria-connector' ),
				'required'          => true,
				'class'             => array( 'form-row-wide' ),
				'autocomplete'      => 'email',
				// Logged-in customers sign up with their account email. A disabled field isn't submitted,
				// which is fine: process_submission() always uses the account email for them.
				'custom_attributes' => is_user_logged_in() ? array( 'disabled' => 'disabled' ) : array(),
			),
			'phone'         => array(
				'type'         => 'tel',
				'label'        => __( 'Phone', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'tel',
			),
			'date_of_birth' => array(
				'type'              => 'date',
				'label'             => __( 'Date of birth', 'atria-connector' ),
				'required'          => false,
				'class'             => array( 'form-row-wide' ),
				'autocomplete'      => 'bday',
				'custom_attributes' => array( 'max' => current_time( 'Y-m-d' ) ),
			),
			'company'       => array(
				'type'         => 'text',
				'label'        => __( 'Company', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'organization',
			),
			'address_1'     => array(
				'type'         => 'text',
				'label'        => __( 'Street address', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'address-line1',
			),
			'address_2'     => array(
				'type'         => 'text',
				'label'        => __( 'Apartment, suite, unit, etc.', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'address-line2',
			),
			'city'          => array(
				'type'         => 'text',
				'label'        => __( 'Suburb', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'autocomplete' => 'address-level2',
			),
			'state'         => array(
				'type'         => 'state',
				'label'        => __( 'State', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-first' ),
				'autocomplete' => 'address-level1',
				// The form has no country field, so states are the store's country's states.
				'country'      => WC()->countries->get_base_country(),
			),
			'postcode'      => array(
				'type'         => 'text',
				'label'        => __( 'Postcode', 'atria-connector' ),
				'required'     => false,
				'class'        => array( 'form-row-last' ),
				'autocomplete' => 'postal-code',
			),
		);

		$fields = apply_filters( 'atria_connector_loyalty_form_fields', $fields );

		// Email is always shown and required: Supabase rejects a form without it.
		$fields['email']['required'] = true;

		return $fields;
	}

	/**
	 * The values to fill the form with: the submitted values after a failed submission,
	 * otherwise the logged-in customer's details.
	 *
	 * @since    1.0.0
	 * @return   array
	 */
	private function get_form_values() {
		if ( null !== $this->submitted_values ) {
			return $this->submitted_values;
		}

		$user = wp_get_current_user();

		if ( ! $user->exists() ) {
			return array();
		}

		$customer = new WC_Customer( $user->ID );

		return array(
			'first_name'    => $customer->get_billing_first_name() ? $customer->get_billing_first_name() : $user->first_name,
			'last_name'     => $customer->get_billing_last_name() ? $customer->get_billing_last_name() : $user->last_name,
			'email'         => $user->user_email,
			'phone'         => $customer->get_billing_phone(),
			'date_of_birth' => (string) get_user_meta( $user->ID, Atria_Connector_Meta::USER_DATE_OF_BIRTH, true ),
			'company'       => $customer->get_billing_company(),
			'address_1'     => $customer->get_billing_address_1(),
			'address_2'     => $customer->get_billing_address_2(),
			'city'          => $customer->get_billing_city(),
			'state'         => $customer->get_billing_state(),
			'postcode'      => $customer->get_billing_postcode(),
		);
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Submission.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Handle a normal (non AJAX) form post: show the result as notices, and redirect on success.
	 *
	 * @since    1.0.0
	 */
	public function handle_form_submit() {
		if ( ! isset( $_POST[ self::SUBMIT_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only checks the form was submitted; the nonce is verified in process_submission().
			return;
		}

		$result = $this->process_submission();

		foreach ( $result['messages'] as $message ) {
			wc_add_notice( $message, $result['success'] ? 'success' : 'error' );
		}

		if ( $result['success'] ) {
			// Post/redirect/get, so a refresh doesn't submit again.
			wp_safe_redirect( home_url( add_query_arg( array() ) ) );
			exit;
		}
	}

	/**
	 * Handle a form submitted with AJAX.
	 *
	 * @since    1.0.0
	 */
	public function handle_ajax_submit() {
		$result = $this->process_submission();

		if ( ! $result['success'] ) {
			wp_send_json_error( array( 'messages' => $result['messages'] ) );
		}

		wp_send_json_success(
			array(
				'html' => $this->get_template_html( 'thank-you', array( 'messages' => $result['messages'] ) ),
			)
		);
	}

	/**
	 * Check and validate a submission, then queue it to be sent to Supabase in the background.
	 *
	 * @since    1.0.0
	 * @return   array  { success: bool, messages: string[] }
	 */
	private function process_submission() {
		$fail = function ( $messages ) {
			return array(
				'success'  => false,
				'messages' => (array) $messages,
			);
		};

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return $fail( __( 'Your session has expired. Please refresh the page and try again.', 'atria-connector' ) );
		}

		if ( ! $this->is_loyalty_enabled() ) {
			return $fail( __( 'Our loyalty program isn\'t open for signups right now.', 'atria-connector' ) );
		}

		$user      = wp_get_current_user();
		$logged_in = $user->exists();

		if ( ! $logged_in && ! $this->allow_guest_signups() ) {
			return $fail( __( 'Please log in to join our loyalty program.', 'atria-connector' ) );
		}

		// Honeypot filled in: a bot. Pretend it worked so it moves on.
		if ( ! empty( $_POST[ self::HONEYPOT_FIELD ] ) ) {
			return array(
				'success'  => true,
				'messages' => array( $this->get_success_message( $logged_in ) ),
			);
		}

		if ( ! $logged_in && ! $this->check_rate_limit() ) {
			return $fail( __( 'Too many signup attempts. Please try again later.', 'atria-connector' ) );
		}

		$fields = $this->get_form_fields();
		$values = $this->read_submitted_values( $fields );

		if ( $logged_in ) {
			$values['email'] = $user->user_email;
		}

		$this->submitted_values = $values;

		$errors = $this->validate_values( $fields, $values );

		if ( ! empty( $errors ) ) {
			return $fail( $errors );
		}

		// A guest can't sign up with an email that belongs to an account, so they can't change someone else's details.
		if ( ! $logged_in && email_exists( $values['email'] ) ) {
			return $fail(
				sprintf(
					/* translators: %s: My Account url. */
					__( 'An account is already registered with this email. Please <a href="%s">log in</a> to join our loyalty program.', 'atria-connector' ),
					esc_url( wc_get_page_permalink( 'myaccount' ) )
				)
			);
		}

		$user_id  = $logged_in ? (int) $user->ID : 0;
		$customer = apply_filters( 'atria_connector_loyalty_form_data', $this->build_customer_data( $values ), $user_id );

		$this->queue_signup( $customer, $user_id );

		$this->submitted_values = null;

		return array(
			'success'  => true,
			'messages' => array( $this->get_success_message( $logged_in ) ),
		);
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Joining at checkout.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Whether to show the "Join our loyalty program" checkbox at checkout: loyalty and the store's
	 * checkout_checkbox setting are on, and the customer isn't a member yet (no barcode saved) or already
	 * joining. Guests only when guest signups are allowed (guest_user_loyalty_signup).
	 *
	 * @since    2.1.0
	 * @param    int $user_id  User id (0 for a guest).
	 * @return   bool
	 */
	public function can_join_at_checkout( $user_id ) {
		if ( ! $this->is_loyalty_enabled() || ! $this->get_setting( 'checkout_checkbox', false ) ) {
			return false;
		}

		$user_id = (int) $user_id;

		if ( $user_id <= 0 ) {
			return $this->allow_guest_signups();
		}

		return '' === (string) get_user_meta( $user_id, Atria_Connector_Meta::USER_BARCODE, true )
			&& ! $this->is_signup_pending( $user_id );
	}

	/**
	 * Sign the customer up from an order where they ticked the checkbox: the same background signup as the
	 * form, with the order's billing details. Once per order.
	 *
	 * @since    2.1.0
	 * @param    WC_Order $order  The order placed.
	 * @return   bool  Whether a signup was queued.
	 */
	public function join_from_order( $order ) {
		if ( 'yes' === $order->get_meta( Atria_Connector_Meta::ORDER_LOYALTY_JOIN ) ) {
			return false;
		}

		$user_id = (int) $order->get_customer_id();

		// Checked again: the settings may have changed since the checkout page was shown.
		if ( ! $this->can_join_at_checkout( $user_id ) ) {
			return false;
		}

		// Logged-in customers join with their account email, as on the form.
		$user  = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		$email = $user && ! empty( $user->user_email ) ? (string) $user->user_email : (string) $order->get_billing_email();

		if ( '' === $email ) {
			return false;
		}

		// A guest order can't sign up an email that belongs to an account, so it can't change someone else's details.
		if ( ! $user && email_exists( $email ) ) {
			Atria_Connector_Logger::info( sprintf( 'Loyalty signup at checkout skipped for order #%s: the email belongs to an account, so they need to log in to join.', $order->get_order_number() ) );
			return false;
		}

		$customer = array(
			'first_name'    => (string) $order->get_billing_first_name(),
			'last_name'     => (string) $order->get_billing_last_name(),
			'email'         => $email,
			'phone'         => (string) $order->get_billing_phone(),
			'company'       => (string) $order->get_billing_company(),
			'address_1'     => (string) $order->get_billing_address_1(),
			'address_2'     => (string) $order->get_billing_address_2(),
			'city'          => (string) $order->get_billing_city(),
			'state'         => (string) $order->get_billing_state(),
			'postcode'      => (string) $order->get_billing_postcode(),
			'date_of_birth' => $user_id > 0 ? (string) get_user_meta( $user_id, Atria_Connector_Meta::USER_DATE_OF_BIRTH, true ) : '',
		);

		$customer = apply_filters( 'atria_connector_loyalty_checkout_data', $customer, $user_id, $order );

		$order->update_meta_data( Atria_Connector_Meta::ORDER_LOYALTY_JOIN, 'yes' );
		$order->add_order_note( __( 'Loyalty: the customer asked to join the loyalty program at checkout.', 'atria-connector' ) );
		$order->save();

		$this->queue_signup( $customer, $user_id );

		return true;
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Background sync.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Queue a submission to be sent to Supabase, and mark a logged-in customer's signup as pending.
	 *
	 * @since    1.0.0
	 * @param    array $customer  The customer data to send.
	 * @param    int   $user_id   User id (0 for a guest).
	 */
	private function queue_signup( $customer, $user_id ) {
		$sync_id = wp_generate_uuid4();

		set_transient(
			self::SYNC_DATA_PREFIX . $sync_id,
			array(
				'customer' => $customer,
				'user_id'  => $user_id,
			),
			self::SYNC_DATA_TTL
		);

		// Log what will be sent, so a signup that fails (or never runs) can be traced and resent.
		Atria_Connector_Logger::info(
			sprintf( 'Loyalty signup %s queued (user #%d).', $sync_id, $user_id ),
			array( 'customer' => $customer )
		);

		if ( $user_id > 0 ) {
			update_user_meta( $user_id, Atria_Connector_Meta::USER_LOYALTY_PENDING, time() );

			// Saved so later orders send the date of birth to Atria too.
			if ( '' !== $customer['date_of_birth'] ) {
				update_user_meta( $user_id, Atria_Connector_Meta::USER_DATE_OF_BIRTH, $customer['date_of_birth'] );
			}
		}

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->sync_signup( $sync_id, 1 );
			return;
		}

		as_enqueue_async_action( self::SYNC_HOOK, array( $sync_id, 1 ), self::SYNC_GROUP );
	}

	/**
	 * Send a queued submission to Supabase.
	 * If it fails, it is kept in the sync queue and sent again from there.
	 *
	 * @since    1.0.0
	 * @param    string $sync_id  Id of the queued submission.
	 * @param    int    $attempt  Not used: kept for jobs scheduled before the sync queue.
	 */
	public function sync_signup( $sync_id, $attempt = 1 ) {
		$data_key = self::SYNC_DATA_PREFIX . $sync_id;
		$data     = get_transient( $data_key );

		if ( ! is_array( $data ) || empty( $data['customer'] ) ) {
			Atria_Connector_Logger::error( sprintf( 'Loyalty signup %s: the submitted data has expired, not sent.', $sync_id ) );
			return;
		}

		// From here the sync queue keeps the data if the send fails.
		delete_transient( $data_key );

		$this->send_signup( $data['customer'], (int) $data['user_id'], $sync_id );
	}

	/**
	 * Send a sign-up again from the sync queue.
	 *
	 * @since    2.1.0
	 * @param    array $row  Sync queue row; payload { customer, user_id }.
	 * @return   string  An Atria_Connector_Sync_Queue::HANDLER_* value.
	 */
	public function retry_from_queue( $row ) {
		if ( empty( $row['payload']['customer'] ) || ! is_array( $row['payload']['customer'] ) ) {
			return Atria_Connector_Sync_Queue::HANDLER_MISSING;
		}

		$user_id = isset( $row['payload']['user_id'] ) ? (int) $row['payload']['user_id'] : 0;

		return $this->send_signup( $row['payload']['customer'], $user_id, 'queue #' . $row['id'] );
	}

	/**
	 * Send a sign-up to Supabase. A failure is kept in the sync queue (one row per email).
	 * For a logged-in customer, then looks them up in Atria, so their member card is ready.
	 *
	 * @since    2.1.0
	 * @param    array  $customer  The customer data to send.
	 * @param    int    $user_id   User id (0 for a guest).
	 * @param    string $label     What to call it in the log (the submission id).
	 * @return   string  An Atria_Connector_Sync_Queue::HANDLER_* value.
	 */
	private function send_signup( $customer, $user_id, $label ) {
		$key    = Atria_Connector_Sync_Queue::customer_key( isset( $customer['email'] ) ? $customer['email'] : '' );
		$result = Atria_Connector_Supabase::send_loyalty_form( $customer );

		if ( is_wp_error( $result ) ) {
			$row = Atria_Connector_Sync_Queue::record_failure(
				array(
					'type'      => Atria_Connector_Sync_Queue::TYPE_CUSTOMER,
					'key'       => $key,
					'object_id' => $user_id,
					'reference' => isset( $customer['email'] ) ? (string) $customer['email'] : '',
					'payload'   => array(
						'customer' => $customer,
						'user_id'  => $user_id,
					),
				),
				$result
			);

			Atria_Connector_Logger::error(
				sprintf( 'Loyalty signup %s failed (user #%d), kept in the sync queue: %s', $label, $user_id, $this->describe_error_response( $result ) ),
				array( 'customer' => $customer )
			);

			// Out of automatic retries: show them the form again, so they can send it themselves.
			if ( $user_id > 0 && Atria_Connector_Sync_Queue::STATUS_ATTENTION === $row['status'] ) {
				delete_user_meta( $user_id, Atria_Connector_Meta::USER_LOYALTY_PENDING );
			}
			return Atria_Connector_Sync_Queue::HANDLER_FAILED;
		}

		Atria_Connector_Sync_Queue::resolve( $key );

		Atria_Connector_Logger::info(
			sprintf(
				'Loyalty signup %s %s (Atria customer ID %s, user #%d).',
				$label,
				! empty( $result['created'] ) ? 'created a customer' : 'updated a customer',
				isset( $result['customer_id'] ) ? $result['customer_id'] : '?',
				$user_id
			),
			array( 'response' => $result )
		);

		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;

		if ( $user ) {
			if ( ! empty( $result['customer_id'] ) ) {
				update_user_meta( $user_id, Atria_Connector_Meta::USER_CUSTOMER_ID, (string) $result['customer_id'] );
			}

			// Look them up now, so their points are saved for when they next visit.
			$member = Atria_Connector_Loyalty_Members::get( $user, true );

			// Already a member with points: start their history with what they had.
			if ( Atria_Connector_Loyalty_Log::add_import( $user_id, isset( $customer['email'] ) ? $customer['email'] : '', $member ) ) {
				Atria_Connector_Logger::info( sprintf( 'Loyalty signup %s: existing balance of %d points added to the loyalty log (user #%d).', $label, $member['balance'], $user_id ) );
			}

			delete_user_meta( $user_id, Atria_Connector_Meta::USER_LOYALTY_PENDING );
		}

		do_action( 'atria_connector_loyalty_signed_up', $result, $customer, $user_id );

		return Atria_Connector_Sync_Queue::HANDLER_SENT;
	}

	/**
	 * Describe a failed transaction response for the log: the status and body, or the error
	 * message when there was no response (e.g. a timeout).
	 *
	 * @since    1.0.0
	 * @param    WP_Error $error  Error from the Supabase client.
	 * @return   string
	 */
	private function describe_error_response( $error ) {
		$data = $error->get_error_data();

		// No HTTP response, e.g. a timeout or connection error.
		if ( ! is_array( $data ) || ! isset( $data['response_code'] ) ) {
			return $error->get_error_message();
		}

		$body = isset( $data['body'] ) ? wp_json_encode( $data['body'] ) : '';

		return sprintf( 'HTTP %d %s', $data['response_code'], $body );
	}

	/**
	 * Whether a logged-in customer's signup is still being synced.
	 *
	 * @since    1.0.0
	 * @param    int $user_id  User id.
	 * @return   bool
	 */
	private function is_signup_pending( $user_id ) {
		$since = (int) get_user_meta( $user_id, Atria_Connector_Meta::USER_LOYALTY_PENDING, true );
		return $since > 0 && ( time() - $since ) < self::PENDING_TTL;
	}

	/**
	 * Read and sanitise the submitted field values.
	 *
	 * @since    1.0.0
	 * @param    array $fields  Form fields.
	 * @return   array
	 */
	private function read_submitted_values( $fields ) {
		$values = array();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in process_submission().
		foreach ( $fields as $key => $field ) {
			$name = self::FIELD_PREFIX . $key;
			$raw  = isset( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised below.

			$values[ $key ] = 'email' === $field['type'] ? sanitize_email( $raw ) : sanitize_text_field( $raw );
		}
		// phpcs:enable

		return $values;
	}

	/**
	 * Validate the submitted values.
	 *
	 * @since    1.0.0
	 * @param    array $fields  Form fields.
	 * @param    array $values  Sanitised values.
	 * @return   string[]  Error messages.
	 */
	private function validate_values( $fields, $values ) {
		$errors = array();

		foreach ( $fields as $key => $field ) {
			if ( ! empty( $field['required'] ) && '' === $values[ $key ] ) {
				$errors[] = sprintf(
					/* translators: %s: field label. */
					__( '%s is a required field.', 'atria-connector' ),
					'<strong>' . esc_html( $field['label'] ) . '</strong>'
				);
			}
		}

		if ( '' !== $values['email'] && ! is_email( $values['email'] ) ) {
			$errors[] = __( 'Please enter a valid email address.', 'atria-connector' );
		}

		if ( ! empty( $values['phone'] ) && ! WC_Validation::is_phone( $values['phone'] ) ) {
			$errors[] = __( 'Please enter a valid phone number.', 'atria-connector' );
		}

		if ( ! empty( $values['date_of_birth'] ) ) {
			$dob = DateTime::createFromFormat( 'Y-m-d', $values['date_of_birth'] );

			if ( ! $dob || $dob->format( 'Y-m-d' ) !== $values['date_of_birth'] || $values['date_of_birth'] > current_time( 'Y-m-d' ) ) {
				$errors[] = __( 'Please enter a valid date of birth.', 'atria-connector' );
			}
		}

		if ( ! empty( $values['postcode'] ) && ! WC_Validation::is_postcode( $values['postcode'], WC()->countries->get_base_country() ) ) {
			$errors[] = __( 'Please enter a valid postcode.', 'atria-connector' );
		}

		return $errors;
	}

	/**
	 * Build the customer object Supabase expects, from the form values.
	 *
	 * @since    1.0.0
	 * @param    array $values  Sanitised values.
	 * @return   array
	 */
	private function build_customer_data( $values ) {
		$keys     = array( 'first_name', 'last_name', 'email', 'phone', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'date_of_birth' );
		$customer = array();

		foreach ( $keys as $key ) {
			$customer[ $key ] = isset( $values[ $key ] ) ? (string) $values[ $key ] : '';
		}

		return $customer;
	}

	/**
	 * The message shown straight after a submission (before it has synced).
	 *
	 * @since    1.0.0
	 * @param    bool $logged_in  Whether the customer is logged in.
	 * @return   string
	 */
	private function get_success_message( $logged_in ) {
		if ( $logged_in ) {
			return __( 'Thanks for joining our loyalty program! We\'re setting up your membership. Your barcode and points will appear in your account shortly.', 'atria-connector' );
		}

		return __( 'Thanks for joining our loyalty program!', 'atria-connector' );
	}

	/**
	 * Allow a limited number of guest signups per IP per hour.
	 *
	 * @since    1.0.0
	 * @return   bool  Whether this signup is allowed.
	 */
	private function check_rate_limit() {
		$key   = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_rate_' . md5( WC_Geolocation::get_ip_address() );
		$count = (int) get_transient( $key );

		if ( self::RATE_LIMIT <= $count ) {
			return false;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Helpers.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Get a setting from the store's Supabase account (cached).
	 *
	 * @since    1.0.0
	 * @param    string $key      Account setting key.
	 * @param    mixed  $default  Value when the account doesn't have the setting, or can't be read.
	 * @return   mixed
	 */
	private function get_setting( $key, $default ) {
		$account = Atria_Connector_Supabase::get_account_settings();
		return array_key_exists( $key, $account ) && null !== $account[ $key ] ? $account[ $key ] : $default;
	}

	/**
	 * Whether the store's loyalty program is on. Off when the account can't be read.
	 *
	 * @since    1.0.0
	 * @return   bool
	 */
	private function is_loyalty_enabled() {
		return (bool) $this->get_setting( 'loyalty_enabled', false );
	}

	/**
	 * Whether people without an account can sign up.
	 *
	 * @since    1.0.0
	 * @return   bool
	 */
	private function allow_guest_signups() {
		return (bool) $this->get_setting( 'guest_user_loyalty_signup', false );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Member view.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Get the member view HTML.
	 *
	 * @since    1.0.0
	 * @param    WP_User $user    The member.
	 * @param    array   $member  From Atria_Connector_Loyalty_Members::get().
	 * @return   string
	 */
	private function get_member_html( $user, $member ) {
		$this->enqueue_styles();

		// An Atria member seen here for the first time (e.g. they made a store account without the signup form):
		// start their history with the points they already had. Once only, so this is a meta check after that.
		if ( Atria_Connector_Loyalty_Log::add_import( $user->ID, $user->user_email, $member ) ) {
			Atria_Connector_Logger::info( sprintf( 'Existing balance of %d points added to the loyalty log (user #%d).', $member['balance'], $user->ID ) );
		}

		$customer   = new WC_Customer( $user->ID );
		$first_name = $customer->get_billing_first_name() ? $customer->get_billing_first_name() : $user->first_name;
		$program    = Atria_Connector_Loyalty_Log::program( Atria_Connector_Supabase::get_account_settings() );
		$balance    = $member['balance'];

		return $this->get_template_html(
			'member',
			array_merge(
				$member,
				array(
					'first_name'        => $first_name,
					'barcode_image_url' => $this->get_barcode_image_url( $member['barcode'] ),
					'program'           => $program,
					'has_reward'        => $program['redeem_points'] > 0 && $program['redeem_reward'] > 0,
					'has_earn'          => $program['earn_amount'] > 0 && $program['earn_points'] > 0,
					'worth'             => null === $balance ? null : Atria_Connector_Loyalty_Log::worth( $balance, $program, wc_get_price_decimals() ),
					'points_to_next'    => null === $balance ? null : Atria_Connector_Loyalty_Log::points_to_next( $balance, $program ),
					'redeemed_worth'    => null === $member['redemption_points'] ? null : $this->points_value( $member['redemption_points'], $program ),
					'this_month'        => Atria_Connector_Loyalty_Log::earned_since( $user->ID, $this->month_start() ),
					'activity'          => $this->get_activity( $user->ID ),
				)
			)
		);
	}

	/**
	 * The member's points history for the Loyalty page: the tab and page from the URL.
	 *
	 * @since    2.1.0
	 * @param    int $user_id  The member.
	 * @return   array { tab, tabs (key => { label, url }), logs, page, total_pages, previous_url, next_url }
	 */
	private function get_activity( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only: which tab and page to show.
		$tab  = Atria_Connector_Loyalty_Log::tab( isset( $_GET[ self::LOG_TAB_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::LOG_TAB_VAR ] ) ) : '' );
		$page = isset( $_GET[ self::LOG_PAGE_VAR ] ) ? max( 1, absint( $_GET[ self::LOG_PAGE_VAR ] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		/**
		 * Rows per page in the Loyalty page's points history.
		 *
		 * @since 2.1.0
		 * @param int $per_page Rows per page.
		 */
		$per_page    = max( 1, (int) apply_filters( 'atria_connector_loyalty_logs_per_page', 10 ) );
		$total_pages = max( 1, (int) ceil( Atria_Connector_Loyalty_Log::count( $user_id, $tab ) / $per_page ) );
		$page        = min( $page, $total_pages );

		$labels = array(
			Atria_Connector_Loyalty_Log::TAB_ALL      => __( 'All activity', 'atria-connector' ),
			Atria_Connector_Loyalty_Log::TAB_EARNED   => __( 'Earned', 'atria-connector' ),
			Atria_Connector_Loyalty_Log::TAB_REDEEMED => __( 'Redeemed', 'atria-connector' ),
		);

		$tabs = array();
		foreach ( $labels as $key => $label ) {
			$tabs[ $key ] = array(
				'label' => $label,
				'url'   => add_query_arg( array( self::LOG_TAB_VAR => $key, self::LOG_PAGE_VAR => false ) ),
			);
		}

		$page_url = function ( $number ) use ( $tab ) {
			return add_query_arg( array( self::LOG_TAB_VAR => $tab, self::LOG_PAGE_VAR => $number > 1 ? $number : false ) );
		};

		$program = Atria_Connector_Loyalty_Log::program( Atria_Connector_Supabase::get_account_settings() );
		$logs    = array();

		foreach ( Atria_Connector_Loyalty_Log::page( $user_id, $tab, $per_page, ( $page - 1 ) * $per_page ) as $row ) {
			$logs[] = $this->get_log_row_display( $row, $user_id, $program );
		}

		return array(
			'tab'          => $tab,
			'tabs'         => $tabs,
			'logs'         => $logs,
			'page'         => $page,
			'total_pages'  => $total_pages,
			'previous_url' => $page > 1 ? $page_url( $page - 1 ) : '',
			'next_url'     => $page < $total_pages ? $page_url( $page + 1 ) : '',
		);
	}

	/**
	 * A points history row with what the table shows: the date in the site's timezone, a link to the
	 * order (when it's the member's), and a note: the reward amount for a redemption, the item count for an order.
	 *
	 * @since    2.1.0
	 * @param    array $row      Loyalty log row.
	 * @param    int   $user_id  The member.
	 * @param    array $program  From Atria_Connector_Loyalty_Log::program().
	 * @return   array  The row, plus date, url and note.
	 */
	private function get_log_row_display( $row, $user_id, $program ) {
		$row['date'] = wp_date( wc_date_format(), strtotime( $row['created_at'] . ' UTC' ) );
		$row['url']  = '';
		$row['note'] = '';

		$order = $row['order_id'] ? wc_get_order( $row['order_id'] ) : false;

		if ( $order && (int) $order->get_customer_id() === (int) $user_id ) {
			$row['url'] = $order->get_view_order_url();
		}

		if ( $row['points_redeemed'] > 0 ) {
			$value = $this->points_value( $row['points_redeemed'], $program );

			if ( null !== $value ) {
				/* translators: %s: reward amount, e.g. $10.00. */
				$row['note'] = sprintf( __( '%s off', 'atria-connector' ), html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES, 'UTF-8' ) );
			}
		} elseif ( $order ) {
			$count = $order->get_item_count();
			/* translators: %d: number of items. */
			$row['note'] = sprintf( _n( '%d item', '%d items', $count, 'atria-connector' ), $count );
		}

		return $row;
	}

	/**
	 * What a number of points is worth, in the store currency (e.g. lifetime redeemed).
	 *
	 * @since    2.1.0
	 * @param    int   $points   Points.
	 * @param    array $program  From Atria_Connector_Loyalty_Log::program().
	 * @return   float|null  Null when the store has no reward set.
	 */
	private function points_value( $points, $program ) {
		if ( $program['redeem_points'] <= 0 || $program['redeem_reward'] <= 0 ) {
			return null;
		}
		return round( (int) $points * $program['redeem_reward'] / $program['redeem_points'], wc_get_price_decimals() );
	}

	/**
	 * The start of this month in the site's timezone, as GMT "Y-m-d H:i:s".
	 *
	 * @since    2.1.0
	 * @return   string
	 */
	private function month_start() {
		$start = new DateTimeImmutable( 'first day of this month midnight', wp_timezone() );
		return $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Get the barcode image url (a Code 128 image from barcodeapi.org).
	 *
	 * @since    1.0.0
	 * @param    string $barcode  The barcode.
	 * @return   string
	 */
	private function get_barcode_image_url( $barcode ) {
		return 'https://barcodeapi.org/api/128/' . rawurlencode( $barcode );
	}

	/**
	 * Load the loyalty styles.
	 *
	 * @since    1.0.0
	 */
	private function enqueue_styles() {
		wp_enqueue_style( 'atria-connector-loyalty', ATRIA_CONNECTOR_PLUGIN_URL . 'public/css/atria-connector-loyalty.css', array(), ATRIA_CONNECTOR_VERSION );
	}

	/**
	 * Load the form script and styles.
	 *
	 * @since    1.0.0
	 */
	private function enqueue_assets() {
		$handle = 'atria-connector-loyalty-form';

		$this->enqueue_styles();
		wp_enqueue_script( $handle, ATRIA_CONNECTOR_PLUGIN_URL . 'public/js/atria-connector-loyalty-form.js', array(), ATRIA_CONNECTOR_VERSION, true );

		wp_localize_script(
			$handle,
			'atriaConnectorLoyaltyForm',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'action'       => self::AJAX_ACTION,
				'submitField'  => self::SUBMIT_FIELD,
				'submitting'   => __( 'Submitting...', 'atria-connector' ),
				'genericError' => __( 'Something went wrong. Please try again.', 'atria-connector' ),
			)
		);
	}

	/**
	 * Get a template's HTML. A theme can override a template by copying it to
	 * yourtheme/atria-connector/loyalty/{name}.php.
	 *
	 * @since    1.0.0
	 * @param    string $name  Template name, without .php.
	 * @param    array  $args  Template variables, available as $args.
	 * @return   string
	 */
	private function get_template_html( $name, $args = array() ) {
		$path = locate_template( 'atria-connector/loyalty/' . $name . '.php' );

		if ( ! $path ) {
			$path = ATRIA_CONNECTOR_PLUGIN_DIR . 'public/partials/loyalty/' . $name . '.php';
		}

		$path = apply_filters( 'atria_connector_loyalty_template', $path, $name, $args );

		if ( ! file_exists( $path ) ) {
			return '';
		}

		ob_start();
		include $path;
		return (string) ob_get_clean();
	}
}
