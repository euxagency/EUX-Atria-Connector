<?php
/**
 * Order customer sync and loyalty points.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Sends an order to Supabase when it reaches a status the store syncs or earns points at.
 *
 * Two jobs per order, each done once:
 *   - Customer sync: at an allowed order status (allowed_order_statuses).
 *   - Points: at an earn status (earn_status), the order's points are calculated and saved on the order
 *     (_atria_connector_earned_points), then sent. 
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Orders {

	const SYNC_HOOK  = ATRIA_CONNECTOR_OPTION_PREFIX . 'sync_order';
	const SYNC_GROUP = 'atria-connector';

	/**
	 * Option prefix for the per-order lock (so two jobs for the same order can't send at once).
	 */
	const LOCK_PREFIX = ATRIA_CONNECTOR_OPTION_PREFIX . 'order_lock_';

	/**
	 * A lock older than this is treated as left behind by a job that died (longer than a transaction can take).
	 */
	const LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Wait before trying again when another sync for the same order is running.
	 */
	const LOCKED_RETRY_DELAY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Register the hooks.
	 *
	 * @since    2.0.0
	 */
	public function register_hooks() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'queue_sync' ), 10, 3 );
		add_action( self::SYNC_HOOK, array( $this, 'sync_order' ), 10, 2 );

		// Orders that failed to send are kept in the sync queue and sent again through here.
		Atria_Connector_Sync_Queue::register_handler( Atria_Connector_Sync_Queue::TYPE_ORDER, array( $this, 'retry_from_queue' ) );
	}

	/**
	 * Send an order again from the sync queue, at the status it failed at.
	 *
	 * @since    2.1.0
	 * @param    array $row  Sync queue row; payload { status }.
	 * @return   string  An Atria_Connector_Sync_Queue::HANDLER_* value.
	 */
	public function retry_from_queue( $row ) {
		$status = isset( $row['payload']['status'] ) ? (string) $row['payload']['status'] : '';

		return $this->sync_order( (int) $row['object_id'], $status );
	}

	/**
	 * Keep a failed send in the sync queue, to be sent again.
	 *
	 * @since    2.1.0
	 * @param    int      $order_id  Order id.
	 * @param    string   $status    The status it failed at.
	 * @param    WP_Error $error     Why it failed.
	 * @param    WC_Order $order     The order, for its number (optional).
	 */
	private function queue_failure( $order_id, $status, $error, $order = null ) {
		Atria_Connector_Sync_Queue::record_failure(
			array(
				'type'      => Atria_Connector_Sync_Queue::TYPE_ORDER,
				'key'       => Atria_Connector_Sync_Queue::order_key( $order_id ),
				'object_id' => $order_id,
				'reference' => $order ? (string) $order->get_order_number() : (string) $order_id,
				'payload'   => array( 'status' => $status ),
			),
			$error
		);
	}

	/**
	 * Queue the sync when an order changes status.
	 *
	 * @since    2.0.0
	 * @param    int    $order_id    Order id.
	 * @param    string $old_status  Previous status, without the wc- prefix.
	 * @param    string $new_status  New status, without the wc- prefix.
	 */
	public function queue_sync( $order_id, $old_status, $new_status ) {
		if ( ! Atria_Connector_Supabase::is_connected() ) {
			return;
		}

		// Release points straight away (no Atria call), so the member can spend the points again.
		$this->maybe_release_redemption( $order_id, $new_status );

		$args = array( (int) $order_id, (string) $new_status );

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->sync_order( $args[0], $args[1] );
			return;
		}

		if ( as_has_scheduled_action( self::SYNC_HOOK, $args, self::SYNC_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::SYNC_HOOK, $args, self::SYNC_GROUP );
	}

	/**
	 * Send an order to Supabase.
	 *
	 * @since    2.0.0
	 * @param    int    $order_id  Order id.
	 * @param    string $status    The status the order changed to.
	 * @return   string  An Atria_Connector_Sync_Queue::HANDLER_* value, for a retry from the sync queue.
	 */
	public function sync_order( $order_id, $status ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return Atria_Connector_Sync_Queue::HANDLER_MISSING;
		}

		$settings = Atria_Connector_Supabase::get_account_settings();

		// No settings (e.g. the API was down when they were fetched): keep it to send once they load.
		if ( empty( $settings ) ) {
			$this->log( 'error', $order_id, 'No store settings available, not synced.' );
			$this->queue_failure(
				$order_id,
				$this->normalise_status( $status ),
				new WP_Error( 'atria_connector_no_settings', __( 'The store settings could not be loaded from the API.', 'atria-connector' ) ),
				$order
			);
			return Atria_Connector_Sync_Queue::HANDLER_FAILED;
		}

		$status     = $this->normalise_status( $status );
		$is_allowed = in_array( $status, $this->get_statuses( $settings, 'allowed_order_statuses' ), true );
		$is_earn    = ! empty( $settings['loyalty_enabled'] ) && in_array( $status, $this->get_statuses( $settings, 'earn_status' ), true );

		// Redeemed points are sent once the order is paid (e.g. processing, completed).
		$is_redeem = $this->has_unsent_redemption( $order ) && in_array( $status, wc_get_is_paid_statuses(), true );

		if ( ! $is_allowed && ! $is_earn && ! $is_redeem ) {
			$this->log( 'debug', $order_id, sprintf( 'Status "%s" is not an allowed, earn or paid status, not synced.', $status ) );
			return Atria_Connector_Sync_Queue::HANDLER_SENT;
		}

		// One job per order at a time, so the same points can't be sent twice.
		// If another job is running, try again after some time (as it may have job pending).
		if ( ! $this->lock( $order_id ) ) {
			$this->log( 'debug', $order_id, 'Another sync for this order is running, trying again shortly.' );

			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + self::LOCKED_RETRY_DELAY, self::SYNC_HOOK, array( (int) $order_id, $status ), self::SYNC_GROUP );
			}
			return Atria_Connector_Sync_Queue::HANDLER_BUSY;
		}

		try {
			// Read the order again now it's locked: another job may have just changed it.
			$order = wc_get_order( $order_id );

			return $order
				? $this->sync_locked_order( $order, $status, $settings, $is_allowed, $is_earn, $is_redeem )
				: Atria_Connector_Sync_Queue::HANDLER_MISSING;
		} finally {
			$this->unlock( $order_id );
		}
	}

	/**
	 * Whether the order has redeemed points that haven't been sent to Atria or given back.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order  The order.
	 * @return   bool
	 */
	private function has_unsent_redemption( $order ) {
		return (int) $order->get_meta( Atria_Connector_Meta::ORDER_REDEEMED_POINTS ) > 0
			&& 'yes' !== $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED )
			&& 'yes' !== $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED );
	}

	/**
	 * Give back the points an order reserved, when it reaches a release status before its redemption was sent to Atria.
	 *
	 * @since    2.0.0
	 * @param    int    $order_id  Order id.
	 * @param    string $status    The status the order changed to.
	 */
	private function maybe_release_redemption( $order_id, $status ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || ! $this->has_unsent_redemption( $order ) ) {
			return;
		}

		$settings = Atria_Connector_Supabase::get_account_settings();

		if ( ! in_array( $this->normalise_status( $status ), $this->get_statuses( $settings, 'release_on_statuses' ), true ) ) {
			return;
		}

		$redeemed = (int) $order->get_meta( Atria_Connector_Meta::ORDER_REDEEMED_POINTS );

		$order->update_meta_data( Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED, 'yes' );
		/* translators: %d: points. */
		$order->add_order_note( sprintf( __( 'Loyalty: %d redeemed points given back (order not paid).', 'atria-connector' ), $redeemed ) );
		$order->save();

		$this->log( 'info', $order_id, sprintf( '%d redeemed points given back (status "%s").', $redeemed, $status ) );
	}

	/**
	 * Calculate the points and send the order, while holding the order's lock.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order       The order.
	 * @param    string   $status      The status the order changed to.
	 * @param    array    $settings    The store's account settings.
	 * @param    bool     $is_allowed  Whether the status is an allowed order status.
	 * @param    bool     $is_earn     Whether the status is an earn status (and loyalty is on).
	 * @param    bool     $is_redeem   Whether the order is paid and has redeemed points to send.
	 * @return   string   HANDLER_SENT (sent, or nothing to send) or HANDLER_FAILED (kept in the sync queue).
	 */
	private function sync_locked_order( $order, $status, $settings, $is_allowed, $is_earn, $is_redeem ) {
		$order_id = $order->get_id();

		// Points: calculated once, at the first earn status the order reaches.
		if ( $is_earn && '' === (string) $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ) ) {
			$points = $this->calculate_earned_points( $order, $settings );

			$order->update_meta_data( Atria_Connector_Meta::ORDER_EARNED_POINTS, $points );
			$order->save();

			$this->log( 'info', $order_id, sprintf( 'Earns %d points (status "%s").', $points, $status ) );
		}

		$earned          = (int) $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS );

        // Check if there are points to sync and if earned points have been synced to Atria.
		$needs_points    = $earned > 0 && 'yes' !== $order->get_meta( Atria_Connector_Meta::ORDER_POINTS_SYNCED );

        // Check if the order has been synced to Atria.
		$needs_customer  = $is_allowed && '' === (string) $order->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID );

		// Redeemed points to send (the order is paid, and they haven't been sent or given back).
		$redeemed          = (int) $order->get_meta( Atria_Connector_Meta::ORDER_REDEEMED_POINTS );
		$needs_redemption  = $is_redeem && $this->has_unsent_redemption( $order );

		if ( ! $needs_points && ! $needs_customer && ! $needs_redemption ) {
			$this->log( 'debug', $order_id, 'Customer and points already synced, nothing to send.' );
			Atria_Connector_Sync_Queue::resolve( Atria_Connector_Sync_Queue::order_key( $order_id ) );
			return Atria_Connector_Sync_Queue::HANDLER_SENT;
		}

		// Set points to send to Atria (which meta should Supabase read).
		$this->set_points_to_send( $order, $needs_points ? $earned : 0, $needs_redemption ? $redeemed : 0 );

		$result = Atria_Connector_Supabase::send_order( $order_id );

		// Remove them again, so a later sync of this order can't send the same points.
		$this->set_points_to_send( $order, 0, 0 );

		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			$this->log( 'error', $order_id, 'Transaction failed: ' . $message );

			/* translators: %s: error message. */
			$order->add_order_note( sprintf( __( 'Atria sync failed: %s', 'atria-connector' ), $message ) );

			// Kept in the sync queue, so it is sent again (the API skips orders it already has).
			$this->queue_failure( $order_id, $status, $result, $order );
			return Atria_Connector_Sync_Queue::HANDLER_FAILED;
		}

		$this->log( 'info', $order_id, 'Transaction sent.', array( 'response' => $result ) );
		Atria_Connector_Sync_Queue::resolve( Atria_Connector_Sync_Queue::order_key( $order_id ) );

		// Any successful transaction syncs the customer.
		$atria_customer_id = isset( $result['customer_id'] ) ? (string) $result['customer_id'] : '';

		if ( '' !== $atria_customer_id ) {
			$order->update_meta_data( Atria_Connector_Meta::ORDER_CUSTOMER_ID, $atria_customer_id );

			$user_id = (int) $order->get_customer_id();

			if ( $user_id > 0 ) {
				update_user_meta( $user_id, Atria_Connector_Meta::USER_CUSTOMER_ID, $atria_customer_id );
			}

			if ( $needs_customer ) {
				$order->add_order_note(
					/* translators: %s: Atria customer id. */
					sprintf( __( 'Customer synced to Atria (Atria customer ID %s).', 'atria-connector' ), $atria_customer_id )
				);
			}
		} else {
			$this->log( 'error', $order_id, 'Transaction returned no customer_id.' );
		}

		// The points went with this transaction.
		if ( $needs_points ) {
			$order->update_meta_data( Atria_Connector_Meta::ORDER_POINTS_SYNCED, 'yes' );

			/* translators: %d: points. */
			$order->add_order_note( sprintf( __( 'Loyalty: %d points earned.', 'atria-connector' ), $earned ) );
		}

		if ( $needs_redemption ) {
			$order->update_meta_data( Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED, 'yes' );

			/* translators: %d: points. */
			$order->add_order_note( sprintf( __( 'Loyalty: %d points redeemed.', 'atria-connector' ), $redeemed ) );
		}

		$order->save();

		// The member's balance changed in Atria: look it up again next time.
		$user_id = (int) $order->get_customer_id();

		if ( $user_id > 0 && ( $needs_points || $needs_redemption ) ) {
			Atria_Connector_Loyalty_Members::clear_cache( $user_id );
		}

		return Atria_Connector_Sync_Queue::HANDLER_SENT;
	}

	/**
	 * Set the allocation and redemption points for the order.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order       The order.
	 * @param    int      $allocation  Earned points to send.
	 * @param    int      $redemption  Redeemed points to send.
	 */
	private function set_points_to_send( $order, $allocation, $redemption ) {
		$keys = array(
			Atria_Connector_Meta::ORDER_SEND_ALLOCATION_POINTS => $allocation,
			Atria_Connector_Meta::ORDER_SEND_REDEMPTION_POINTS => $redemption,
		);

		foreach ( $keys as $key => $points ) {
			if ( $points > 0 ) {
				$order->update_meta_data( $key, $points );
			} else {
				$order->delete_meta_data( $key );
			}
		}

		$order->save();
	}

	/**
	 * Calculate the points an order earns.
	 *
	 * @since    2.0.0
	 * @param    WC_Order $order     The order.
	 * @param    array    $settings  The store's account settings (earn_amount, earn_points).
	 * @return   int
	 */
	private function calculate_earned_points( $order, $settings ) {
		$earn_amount = isset( $settings['earn_amount'] ) ? (float) $settings['earn_amount'] : 0;
		$earn_points = isset( $settings['earn_points'] ) ? (float) $settings['earn_points'] : 0;

		if ( $earn_amount <= 0 || $earn_points <= 0 ) {
			return 0;
		}

		$products = 0.0;

        // Spent = Line items including tax, excluding shipping and fees.
        // Exclude any coupon discounts.
		foreach ( $order->get_items() as $item ) {
			$products += (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
		}

		$discounts = (float) $order->get_discount_total() + (float) $order->get_discount_tax();
		$spent     = max( 0, round( $products - $discounts, 2 ) );

        // Points = floor( spent / earn_amount ) * earn_points.
		return (int) ( floor( round( $spent / $earn_amount, 6 ) ) * $earn_points );
	}

	/**
	 * Get a list of statuses from the settings, without the wc- prefix.
	 *
	 * @since    2.0.0
	 * @param    array  $settings  The store's account settings.
	 * @param    string $key       Settings key, e.g. allowed_order_statuses or earn_status.
	 * @return   string[]
	 */
	private function get_statuses( $settings, $key ) {
		$statuses = isset( $settings[ $key ] ) ? (array) $settings[ $key ] : array();

		return array_map( array( $this, 'normalise_status' ), $statuses );
	}

	/**
	 * Remove the wc- prefix from a status.
	 *
	 * @since    2.0.0
	 * @param    string $status  Order status.
	 * @return   string
	 */
	private function normalise_status( $status ) {
		return preg_replace( '/^wc-/', '', (string) $status );
	}

	/**
	 * Take the order's lock. A lock left behind by a job that died is taken over once it's old.
	 *
	 * @since    2.0.0
	 * @param    int $order_id  Order id.
	 * @return   bool  Whether the lock was taken.
	 */
	private function lock( $order_id ) {
		$key = self::LOCK_PREFIX . $order_id;

		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}

		if ( time() - (int) get_option( $key, 0 ) > self::LOCK_TTL ) {
			update_option( $key, time(), false );
			return true;
		}

		return false;
	}

	/**
	 * Release the order's lock.
	 *
	 * @since    2.0.0
	 * @param    int $order_id  Order id.
	 */
	private function unlock( $order_id ) {
		delete_option( self::LOCK_PREFIX . $order_id );
	}

	/**
	 * Write an order sync message to the Atria Connector WC log.
	 *
	 * @since    2.0.0
	 * @param    string $level     Log level: error, warning, info or debug.
	 * @param    int    $order_id  Order id.
	 * @param    string $message   Message.
	 * @param    array  $context   Data to keep with the entry, shown collapsed in the WC log viewer.
	 */
	private function log( $level, $order_id, $message, $context = array() ) {
		Atria_Connector_Logger::$level( sprintf( 'Order #%d: %s', $order_id, $message ), $context );
	}
}
