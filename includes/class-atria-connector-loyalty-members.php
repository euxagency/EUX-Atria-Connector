<?php
/**
 * Loyalty members.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Looks up a customer's loyalty membership in Atria (barcode and points), and works out the points
 * they can spend.
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Members {

	/**
	 * Transient prefix and lifetime for a member's Atria lookup, for customers without saved points
	 * (e.g. not a member).
	 *
	 * Cleared when the balance changes (an order's points synced, a loyalty signup,
	 * the check when placing an order with points).
	 */
	const CACHE_PREFIX = ATRIA_CONNECTOR_OPTION_PREFIX . 'member_';
	const CACHE_TTL    = 12 * HOUR_IN_SECONDS;

	/**
	 * Transient prefix set when Atria can't be reached, so the lookup isn't retried on every page.
	 */
	const RETRY_WAIT_PREFIX = ATRIA_CONNECTOR_OPTION_PREFIX . 'member_retry_';
	const RETRY_WAIT        = 5 * MINUTE_IN_SECONDS;

	/**
	 * Get a customer's loyalty membership.
	 * A member is an Atria customer with a barcode.
	 *
	 * @since    2.0.0
	 * @param    WP_User $user   The customer.
	 * @param    bool    $fresh  Ask Atria, not the saved points or the cache.
	 * @return   array|null  { barcode, allocation_points, redemption_points, balance } (points are null
	 *                       when Atria can't be reached), or null when they aren't a member.
	 */
	public static function get( $user, $fresh = false ) {
		$cache_key = self::CACHE_PREFIX . $user->ID;

		// Atria lookup is only asked the first time (or when $fresh: placing an order with points, after a signup).
		// Otherwise, read from the points Supabase saves in user meta when it has them; or from cache.
		if ( $fresh ) {
			delete_transient( $cache_key );
		} else {
			$saved = self::get_saved( $user->ID );

			if ( null !== $saved ) {
				return $saved;
			}

			$cached = get_transient( $cache_key );

			if ( is_array( $cached ) ) {
				return $cached['member'];
			}
		}

		$customer = Atria_Connector_Supabase::lookup_customer( $user->user_email );

		if ( is_wp_error( $customer ) ) {
			$data = $customer->get_error_data();

			// Not in Atria: not a member.
			if ( is_array( $data ) && isset( $data['response_code'] ) && 404 === (int) $data['response_code'] ) {
				set_transient( $cache_key, array( 'member' => null ), self::CACHE_TTL );
				return null;
			}

			// Atria can't be reached: the saved barcode without points.
			// Not cached, so it's tried again
			// after a short wait (prevent the warm-up retrying on every page).
			set_transient( self::RETRY_WAIT_PREFIX . $user->ID, 1, self::RETRY_WAIT );

			$barcode = (string) get_user_meta( $user->ID, Atria_Connector_Meta::USER_BARCODE, true );

			if ( '' === $barcode ) {
				return null;
			}

			return array(
				'barcode'           => $barcode,
				'allocation_points' => null,
				'redemption_points' => null,
				'balance'           => null,
			);
		}

		$barcode = isset( $customer['barcode'] ) ? (string) $customer['barcode'] : '';
		$member  = null;

		if ( '' !== $barcode ) {
			$allocation = isset( $customer['allocation_points'] ) ? (int) $customer['allocation_points'] : 0;
			$redemption = isset( $customer['redemption_points'] ) ? (int) $customer['redemption_points'] : 0;

			$member = array(
				'barcode'           => $barcode,
				'allocation_points' => $allocation,
				'redemption_points' => $redemption,
				'balance'           => $allocation - $redemption,
			);

			update_user_meta( $user->ID, Atria_Connector_Meta::USER_BARCODE, $barcode );
			self::save( $user->ID, $member );
		}

		if ( ! empty( $customer['id'] ) ) {
			update_user_meta( $user->ID, Atria_Connector_Meta::USER_CUSTOMER_ID, (string) $customer['id'] );
		}

		set_transient( $cache_key, array( 'member' => $member ), self::CACHE_TTL );

		return $member;
	}

	/**
	 * The member from the saved points: needs the barcode and a balance; the lifetime totals are null when
	 * they weren't saved.
	 *
	 * @since    2.1.0
	 * @param    int $user_id  User id.
	 * @return   array|null  As get(), or null when nothing usable is saved.
	 */
	public static function get_saved( $user_id ) {
		$barcode = (string) get_user_meta( $user_id, Atria_Connector_Meta::USER_BARCODE, true );
		$balance = self::saved_points( $user_id, Atria_Connector_Meta::USER_ATRIA_BALANCE );

		if ( '' === $barcode || null === $balance ) {
			return null;
		}

		return array(
			'barcode'           => $barcode,
			'allocation_points' => self::saved_points( $user_id, Atria_Connector_Meta::USER_ATRIA_ALLOCATION_POINTS ),
			'redemption_points' => self::saved_points( $user_id, Atria_Connector_Meta::USER_ATRIA_REDEMPTION_POINTS ),
			'balance'           => $balance,
		);
	}

	/**
	 * A saved points value, or null when it's missing or not a number.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return int|null
	 */
	private static function saved_points( $user_id, $key ) {
		$value = get_user_meta( $user_id, $key, true );

		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Save the points from a lookup in the same meta Supabase uses, so the next visit doesn't ask Atria.
	 *
	 * @param int   $user_id User id.
	 * @param array $member  From the lookup.
	 */
	private static function save( $user_id, $member ) {
		update_user_meta( $user_id, Atria_Connector_Meta::USER_ATRIA_ALLOCATION_POINTS, $member['allocation_points'] );
		update_user_meta( $user_id, Atria_Connector_Meta::USER_ATRIA_REDEMPTION_POINTS, $member['redemption_points'] );
		update_user_meta( $user_id, Atria_Connector_Meta::USER_ATRIA_BALANCE, $member['balance'] );
	}

	/**
	 * Clear a customer's cached lookup.
	 *
	 * @since    2.0.0
	 * @param    int $user_id  User id.
	 */
	public static function clear_cache( $user_id ) {
		delete_transient( self::CACHE_PREFIX . $user_id );
	}

	/**
	 * Whether a customer's lookup should be warmed: no saved points, nothing cached, and Atria didn't just fail.
	 *
	 * @since    2.0.0
	 * @param    int $user_id  User id.
	 * @return   bool
	 */
	public static function needs_warm( $user_id ) {
		return null === self::get_saved( $user_id )
			&& false === get_transient( self::CACHE_PREFIX . $user_id )
			&& false === get_transient( self::RETRY_WAIT_PREFIX . $user_id );
	}

	/**
	 * Points a member can spend: their Atria balance, minus points reserved (points redeemed on their orders
	 * that haven't been sent to Atria yet so the same points can't be spent twice).
	 *
	 * @since    2.0.0
	 * @param    WP_User    $user              The member.
	 * @param    array|null $member            From get(), or null to look it up.
	 * @param    int        $exclude_order_id  An order whose redemption doesn't count (the order being placed).
	 * @return   int  0 when they aren't a member, or the balance isn't available.
	 */
	public static function get_available_points( $user, $member = null, $exclude_order_id = 0 ) {
		if ( null === $member ) {
			$member = self::get( $user );
		}

		if ( null === $member || null === $member['balance'] ) {
			return 0;
		}

		return max( 0, (int) $member['balance'] - self::get_reserved_points( $user->ID, $exclude_order_id ) );
	}

	/**
	 * Points reserved by a customer's orders: redeemed at checkout, not sent to Atria yet,
	 * and not released.
	 *
	 * @since    2.0.0
	 * @param    int $user_id           User id.
	 * @param    int $exclude_order_id  An order not to count (the order being placed, which checkout may reuse).
	 * @return   int
	 */
	public static function get_reserved_points( $user_id, $exclude_order_id = 0 ) {
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => array_keys( wc_get_order_statuses() ),
				'exclude'     => $exclude_order_id > 0 ? array( (int) $exclude_order_id ) : array(),
				'limit'       => -1,
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only a member's few orders with a redemption.
					array(
						'key'     => Atria_Connector_Meta::ORDER_REDEEMED_POINTS,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$reserved = 0;

		foreach ( $orders as $order ) {
			$reserved += (int) $order->get_meta( Atria_Connector_Meta::ORDER_REDEEMED_POINTS );
		}

		return $reserved;
	}
}
