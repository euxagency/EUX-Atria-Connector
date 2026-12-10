<?php
/**
 * Loyalty points redemption at checkout.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 */

/**
 * Lets logged-in loyalty members use their points at checkout.

 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Redeem {

	/**
	 * Classic checkout checkbox field, and its nonce.
	 */
	const FIELD        = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_redeem';
	const NONCE_ACTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_redeem';
	const NONCE_FIELD  = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_redeem_nonce';

	/**
	 * WooCommerce session key holding the member's choice to redeem.
	 */
	const SESSION_KEY = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_redeem';

	/**
	 * Cart fee id for the reward.
	 */
	const FEE_ID = 'atria-connector-loyalty-reward';

	/**
	 * Store API namespace for the block checkout (cart data and the update callback).
	 */
	const BLOCK_NAMESPACE = 'atria-connector-loyalty-redeem';

	/**
	 * The redemption applied to the cart in this request: { points, amount }, or null.
	 *
	 * @since    2.0.0
	 * @var      array|null
	 */
	private $applied = null;

	/**
	 * Register the hooks.
	 *
	 * @since    2.0.0
	 */
	public function register_hooks() {
		// Both checkouts: the reward fee.
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_reward_fee' ) );

		// Classic checkout.
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_classic_option' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'read_classic_choice_from_review' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'read_classic_choice_on_submit' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_checkout' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_classic_order' ) );

		// Block checkout.
		add_action( 'woocommerce_blocks_loaded', array( $this, 'register_block_integration' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'save_block_order' ) );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Offer.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Get the logged-in member and their Atria lookup, when they can redeem.
	 *
	 * @since    2.0.0
	 * @param    bool $fresh  Ask Atria, not the saved points.
	 * @return   array|null  { user, member }, or null when not logged in, not a member, or loyalty is off.
	 */
	private function get_member( $fresh = false ) {
		$settings = Atria_Connector_Supabase::get_account_settings();

		if ( empty( $settings['loyalty_enabled'] ) ) {
			return null;
		}

		$user = wp_get_current_user();

		if ( ! $user->exists() ) {
			return null;
		}

		$member = Atria_Connector_Loyalty_Members::get( $user, $fresh );

		// Not a member, or Atria can't be reached (no balance to spend from).
		if ( null === $member || null === $member['balance'] ) {
			return null;
		}

		return array(
			'user'   => $user,
			'member' => $member,
		);
	}

	/**
	 * Work out the member's redemption for the current cart: as much as both their points and the
	 * cart allow, capped at the items total (after coupons, including GST).
	 *
	 * @since    2.0.0
	 * @param    int $available  Points the member can spend.
	 * @return   array|null  { points, amount }, or null when they can't redeem anything.
	 */
	private function get_offer( $available ) {
		$settings      = Atria_Connector_Supabase::get_account_settings();
		$redeem_points = isset( $settings['redeem_points'] ) ? (int) $settings['redeem_points'] : 0;
		$reward        = isset( $settings['redeem_reward'] ) ? (float) $settings['redeem_reward'] : 0;
		$items_total   = $this->get_items_total();

		if ( $redeem_points <= 0 || $reward <= 0 || $available <= 0 || $items_total <= 0 ) {
			return null;
		}

		$decimals = wc_get_price_decimals();

		if ( ! empty( $settings['whole_rewards_only'] ) ) {
			// Whole rewards only: e.g. 40 points = $1, so 95 points gives 2 rewards ($2 for 80 points).
			$rewards = min(
				(int) floor( $available / $redeem_points ),
				(int) floor( round( $items_total / $reward, 6 ) )
			);

			if ( $rewards <= 0 ) {
				return null;
			}

			return array(
				'points' => $rewards * $redeem_points,
				'amount' => round( $rewards * $reward, $decimals ),
			);
		}

		// Part rewards: each point is worth reward / redeem_points, rounded down to the cent.
		$point_value = $reward / $redeem_points;
		$factor      = pow( 10, $decimals );
		$amount      = floor( round( min( $available * $point_value, $items_total ) * $factor, 6 ) ) / $factor;

		if ( $amount <= 0 ) {
			return null;
		}

		return array(
			'points' => min( $available, (int) ceil( round( $amount / $point_value, 6 ) ) ),
			'amount' => $amount,
		);
	}

	/**
	 * The cart's items total, after coupons and including GST (excluding shipping and additional fees).
	 *
	 * @since    2.0.0
	 * @return   float
	 */
	private function get_items_total() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		return (float) WC()->cart->get_cart_contents_total() + (float) WC()->cart->get_cart_contents_tax();
	}

	/**
	 * Get the logged-in member's current offer.
	 *
	 * @since    2.0.0
	 * @param    bool $fresh  Ask Atria, not the saved points.
	 * @return   array|null  { points, amount }, or null.
	 */
	private function get_current_offer( $fresh = false ) {
		$member = $this->get_member( $fresh );

		if ( ! $member ) {
			return null;
		}

		$available = Atria_Connector_Loyalty_Members::get_available_points( $member['user'], $member['member'], $this->get_retry_order_id() );

		return $this->get_offer( $available );
	}

	/**
	 * The order Woocommerce will reuse if the customer is trying again after a failed payment.
	 *
	 * When a payment fails and the customer tries again, WooCommerce reuses the same order (classic
	 * checkout: the "order awaiting payment"; block checkout: the "draft order"). 
	 *
	 * @since    2.0.0
	 * @return   int  Order id, or 0 when there isn't one.
	 */
	private function get_retry_order_id() {
		if ( ! WC()->session ) {
			return 0;
		}

        // Classic checkout's order awaiting payment.
		$order_id = (int) WC()->session->get( 'order_awaiting_payment' );

        // Block checkout's draft order.
		if ( $order_id <= 0 ) {
			$order_id = (int) WC()->session->get( 'store_api_draft_order' );
		}

		return $order_id;
	}

	/**
	 * Whether the member chose to redeem (saved in the WooCommerce session).
	 *
	 * @since    2.0.0
	 * @return   bool
	 */
	private function is_selected() {
		return WC()->session && WC()->session->get( self::SESSION_KEY );
	}

	/**
	 * Save the member's choice to the WooCommerce session.
	 *
	 * @since    2.0.0
	 * @param    bool $selected  Whether to redeem.
	 */
	private function set_selected( $selected ) {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, is_user_logged_in() && $selected );
		}
	}

	/**
	 * The redeem checkout option label at checkout.
	 *
	 * @since    2.0.0
	 * @param    array $offer  { points, amount }.
	 * @param    bool  $html   True for the classic checkout: the amount is formatted with HTML, and
	 *                         "(optional)" is left out because WooCommerce adds it to optional fields.
	 *                         False for the block checkout: plain text, with "(optional)".
	 * @return   string
	 */
	private function get_label( $offer, $html ) {
		$amount = wc_price( $offer['amount'] );
		$points = number_format_i18n( $offer['points'] );

		if ( $html ) {
			return sprintf(
				/* translators: 1: reward amount, 2: points. */
				__( 'You have %1$s in loyalty credit (%2$s pts) — apply it to this order?', 'atria-connector' ),
				$amount,
				$points
			);
		}

		return sprintf(
			/* translators: 1: reward amount, 2: points. */
			__( 'You have %1$s in loyalty credit (%2$s pts) — apply it to this order? (optional)', 'atria-connector' ),
			html_entity_decode( wp_strip_all_tags( $amount ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
			$points
		);
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Both checkouts.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Add the reward to the cart as a negative fee, when the member chose to redeem.
	 *
	 * @since    2.0.0
	 * @param    WC_Cart $cart  The cart.
	 */
	public function apply_reward_fee( $cart ) {
		$this->applied = null;

		if ( ( is_admin() && ! wp_doing_ajax() ) || ! $this->is_selected() ) {
			return;
		}

		$offer = $this->get_current_offer();

		if ( ! $offer ) {
			return;
		}

		$cart->fees_api()->add_fee(
			array(
				'id'      => self::FEE_ID,
				'name'    => __( 'Loyalty credit', 'atria-connector' ),
				'amount'  => -$offer['amount'],
				'taxable' => false,
			)
		);

		$this->applied = $offer;
	}

	/**
	 * When an order with loyalty credit is placed, check with a fresh Atria lookup that the member still
	 * has the points.
	 *
	 * @since    2.0.0
	 * @return   string  Message for the customer when the credit changed, or '' when the order can go ahead.
	 */
	private function check_credit_on_place_order() {
		if ( ! $this->applied ) {
			return '';
		}

		$offer = $this->get_current_offer( true );

		if ( $offer && $offer['points'] >= $this->applied['points'] ) {
			return '';
		}

        // When no credit left.
		if ( ! $offer ) {
			$this->set_selected( false );
			return __( 'Your loyalty credit is no longer available. Please review your order total and place your order again.', 'atria-connector' );
		}

        // Update with the new credit amount.
		return sprintf(
			/* translators: 1: new credit amount, 2: points. */
			__( 'Your loyalty credit has changed to %1$s (%2$s pts). Please review your order total and place your order again.', 'atria-connector' ),
			html_entity_decode( wp_strip_all_tags( wc_price( $offer['amount'] ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
			number_format_i18n( $offer['points'] )
		);
	}

	/**
	 * Save the redemption on the order. The points stay reserved until the order is paid and synced.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order  The order being placed.
	 */
	private function save_redemption( $order ) {
        // Without a redemption, removes one left from an earlier attempt (checkout may reuse an unpaid order).
		if ( ! $this->applied ) {
			$order->delete_meta_data( Atria_Connector_Meta::ORDER_REDEEMED_POINTS );
			$order->delete_meta_data( Atria_Connector_Meta::ORDER_REDEEMED_AMOUNT );
			return;
		}

		$order->update_meta_data( Atria_Connector_Meta::ORDER_REDEEMED_POINTS, $this->applied['points'] );
		$order->update_meta_data( Atria_Connector_Meta::ORDER_REDEEMED_AMOUNT, $this->applied['amount'] );

		Atria_Connector_Logger::info(
			sprintf( 'Order #%d: %d points redeemed for %s off (reserved until paid).', $order->get_id(), $this->applied['points'], $this->applied['amount'] )
		);

		$this->set_selected( false );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Classic checkout.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Show the loyalty credit checkbox above the payment methods, when the member can redeem.
	 *
	 * @since    2.0.0
	 */
	public function render_classic_option() {
		$offer = $this->get_current_offer();

		if ( ! $offer ) {
			return;
		}

		echo '<div class="atria-connector-loyalty-redeem">';
		woocommerce_form_field(
			self::FIELD,
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide' ),
				'label' => wp_kses_post( $this->get_label( $offer, true ) ),
			),
			$this->is_selected() ? 1 : 0
		);
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '</div>';
	}

	/**
	 * Load the checkout scripts: refresh the classic checkout totals when the checkbox changes,
	 * and the block checkout option.
	 *
	 * @since    2.0.0
	 */
	public function enqueue_scripts() {
		if ( ! is_checkout() || ! is_user_logged_in() ) {
			return;
		}

		// Classic checkout.
		if ( wp_script_is( 'wc-checkout', 'enqueued' ) ) {
			wp_add_inline_script(
				'wc-checkout',
				'jQuery( function ( $ ) { $( document.body ).on( "change", "input[name=\'' . esc_js( self::FIELD ) . '\']", function () { $( document.body ).trigger( "update_checkout" ); } ); } );'
			);
		}

		// Block checkout. Only loads when the block checkout scripts are on the page (its dependencies).
		wp_enqueue_script(
			'atria-connector-loyalty-redeem-block',
			ATRIA_CONNECTOR_PLUGIN_URL . 'public/js/atria-connector-loyalty-redeem-block.js',
			array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element' ),
			ATRIA_CONNECTOR_VERSION,
			true
		);
	}

	/**
	 * Save the checkbox to the session when the classic checkout totals refresh.
	 *
	 * @since    2.0.0
	 * @param    string $post_data  The serialised checkout form.
	 */
	public function read_classic_choice_from_review( $post_data ) {
		parse_str( (string) $post_data, $fields );
		$this->set_selected( ! empty( $fields[ self::FIELD ] ) );
	}

	/**
	 * Read the checkbox when the classic checkout is submitted.
	 *
	 * @since    2.0.0
	 */
	public function read_classic_choice_on_submit() {
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';

		$this->set_selected( wp_verify_nonce( $nonce, self::NONCE_ACTION ) && ! empty( $_POST[ self::FIELD ] ) );
	}

	/**
	 * When a classic checkout order is placed, check the member still has the points.
	 *
	 * @since    2.0.0
	 * @param    array    $data    The posted checkout data.
	 * @param    WP_Error $errors  Checkout errors.
	 */
	public function validate_classic_checkout( $data, $errors ) {
		$message = $this->check_credit_on_place_order();

		if ( '' === $message ) {
			return;
		}

		// Refresh the checkout totals, so the customer sees the new credit and total.
		if ( WC()->session ) {
			WC()->session->set( 'refresh_totals', true );
		}

		$errors->add( self::FIELD, $message );
	}

	/**
	 * Save the redemption on a classic checkout order.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order  The order being created.
	 */
	public function save_classic_order( $order ) {
		$this->save_redemption( $order );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Block checkout.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Register the block checkout data (the offer, read by the block script) and the update
	 * callback (the block script's checkbox).
	 *
	 * @since    2.0.0
	 */
	public function register_block_integration() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::BLOCK_NAMESPACE,
				'data_callback'   => array( $this, 'get_block_data' ),
				'schema_callback' => array( $this, 'get_block_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::BLOCK_NAMESPACE,
				'callback'  => array( $this, 'update_from_block' ),
			)
		);
	}

	/**
	 * The cart data the block script reads: whether there's an offer, its label, and the choice.
	 *
	 * @since    2.0.0
	 * @return   array
	 */
	public function get_block_data() {
		$offer = is_user_logged_in() ? $this->get_current_offer() : null;

		return array(
			'available' => (bool) $offer,
			'label'     => $offer ? $this->get_label( $offer, false ) : '',
			'selected'  => $offer && $this->is_selected(),
		);
	}

	/**
	 * Schema for get_block_data().
	 *
	 * @since    2.0.0
	 * @return   array
	 */
	public function get_block_schema() {
		return array(
			'available' => array(
				'description' => __( 'Whether the member can use loyalty credit on this cart.', 'atria-connector' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'label'     => array(
				'description' => __( 'The loyalty credit option label.', 'atria-connector' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'selected'  => array(
				'description' => __( 'Whether the member chose to use their loyalty credit.', 'atria-connector' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Save the block checkout checkbox to the session (Woocommerce then recalculates the cart).
	 *
	 * @since    2.0.0
	 * @param    array $data  { redeem: bool }.
	 */
	public function update_from_block( $data ) {
		$this->set_selected( ! empty( $data['redeem'] ) );
	}

	/**
	 * When a block checkout order is placed, check the member still has the points, then save
	 * the redemption on the order.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order  The order being placed.
	 * @throws   \Automattic\WooCommerce\StoreApi\Exceptions\RouteException  When the credit changed.
	 */
	public function save_block_order( $order ) {
		$message = $this->check_credit_on_place_order();

		// The block script refreshes the cart after this error, so the customer sees the new credit and total.
		if ( '' !== $message ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'atria_connector_loyalty_credit_changed',
				esc_html( $message ),
				400
			);
		}

		$this->save_redemption( $order );
	}
}
