<?php
/**
 * "Join our loyalty program" checkbox at checkout.
 *
 * @link       http://eux.com.au
 * @since      2.1.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 */

/**
 * Shows a "Join our loyalty program" checkbox at checkout when the store's checkout_checkbox setting is on,
 * and signs the customer up when they tick it and place the order.
 *
 * Who sees it is decided by Atria_Connector_Loyalty_Public::can_join_at_checkout(): customers who aren't
 * members yet, and guests only when guest signups are allowed. The signup is the same background job as the
 * Loyalty page form, with the order's billing details.
 *
 *   - Block checkout: a WooCommerce additional checkout field (no script of our own).
 *   - Classic checkout: a checkbox under the order notes.
 *
 * @since      2.1.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Checkout {

	/**
	 * Block checkout field id (WooCommerce needs "namespace/name").
	 */
	const BLOCK_FIELD_ID = 'atria-connector/loyalty-join';

	/**
	 * Classic checkout field name.
	 */
	const CLASSIC_FIELD = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_join';

	/**
	 * The loyalty signup.
	 *
	 * @since    2.1.0
	 * @var      Atria_Connector_Loyalty_Public
	 */
	private $loyalty;

	/**
	 * @since    2.1.0
	 * @param    Atria_Connector_Loyalty_Public $loyalty  The loyalty signup.
	 */
	public function __construct( $loyalty ) {
		$this->loyalty = $loyalty;
	}

	/**
	 * Register the hooks.
	 *
	 * @since    2.1.0
	 */
	public function register_hooks() {
		// Block checkout.
		add_action( 'woocommerce_init', array( $this, 'register_block_field' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'join_from_block_order' ) );

		// Classic checkout. Under the order notes: that part of the page isn't reloaded when the totals
		// update, so the tick stays.
		add_action( 'woocommerce_after_order_notes', array( $this, 'render_classic_checkbox' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'join_from_classic_order' ), 10, 3 );
	}

	/**
	 * The checkbox label.
	 *
	 * @since    2.1.0
	 * @return   string
	 */
	private function get_label() {
		return (string) apply_filters( 'atria_connector_loyalty_checkout_label', __( 'Join our loyalty program', 'atria-connector' ) );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Block checkout.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Add the checkbox to the block checkout, for customers who can join.
	 * Registered per request, so it's only there for them (checking the page and placing the order are
	 * requests by the same customer).
	 *
	 * @since    2.1.0
	 */
	public function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		// Not on admin pages (e.g. the order screen); still on the Store API, which isn't an admin request.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		if ( ! $this->loyalty->can_join_at_checkout( get_current_user_id() ) ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD_ID,
				'label'    => $this->get_label(),
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);
	}

	/**
	 * Sign the customer up when they ticked the block checkout checkbox.
	 *
	 * @since    2.1.0
	 * @param    WC_Order $order  The order placed.
	 */
	public function join_from_block_order( $order ) {
		if ( $this->is_ticked_in_block_order( $order ) ) {
			$this->loyalty->join_from_order( $order );
		}
	}

	/**
	 * Whether the block checkout checkbox was ticked on the order.
	 *
	 * @since    2.1.0
	 * @param    WC_Order $order  The order.
	 * @return   bool
	 */
	private function is_ticked_in_block_order( $order ) {
		// WooCommerce saves an order field as order meta "_wc_other/{field id}" (a checkbox as "1" or "0").
		// Read directly: the class with a getter for it has moved between WooCommerce versions.
		$prefix = class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields' )
			? \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::get_group_key( 'other' )
			: '_wc_other/';

		return true === rest_sanitize_boolean( $order->get_meta( $prefix . self::BLOCK_FIELD_ID ) );
	}

	/*
	 *--------------------------------------------------------------------------------
	 * Classic checkout.
	 *--------------------------------------------------------------------------------
	 */

	/**
	 * Show the checkbox on the classic checkout, for customers who can join.
	 *
	 * @since    2.1.0
	 */
	public function render_classic_checkbox() {
		if ( ! $this->loyalty->can_join_at_checkout( get_current_user_id() ) ) {
			return;
		}

		woocommerce_form_field(
			self::CLASSIC_FIELD,
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide', 'atria-connector-loyalty-join' ),
				'label' => $this->get_label(),
			),
			0
		);
	}

	/**
	 * Sign the customer up when they ticked the classic checkout checkbox.
	 *
	 * @since    2.1.0
	 * @param    int           $order_id     Order id.
	 * @param    array         $posted_data  Checkout fields.
	 * @param    WC_Order|null $order        The order placed.
	 */
	public function join_from_classic_order( $order_id, $posted_data = array(), $order = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked the checkout nonce.
		if ( empty( $_POST[ self::CLASSIC_FIELD ] ) ) {
			return;
		}

		$order = is_object( $order ) ? $order : wc_get_order( $order_id );

		if ( $order ) {
			$this->loyalty->join_from_order( $order );
		}
	}
}
