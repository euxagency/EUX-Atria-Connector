<?php
/**
 * Meta keys
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * The user and order meta keys the plugin reads and writes.
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Meta {

	/**
	 * User meta: the Atria customer id, saved after a successful sync.
	 */
	const USER_CUSTOMER_ID = ATRIA_CONNECTOR_OPTION_PREFIX . 'customer_id';

	/**
	 * User meta: date of birth from the loyalty form (Y-m-d).
	 * Read by Supabase's order mapping as customer.meta.atria_connector_date_of_birth.
	 */
	const USER_DATE_OF_BIRTH = ATRIA_CONNECTOR_OPTION_PREFIX . 'date_of_birth';

	/**
	 * User meta: the member's loyalty barcode, from the Atria customer lookup.
	 * Kept so the member card still shows when Atria can't be reached.
	 */
	const USER_BARCODE = ATRIA_CONNECTOR_OPTION_PREFIX . 'barcode';

	/**
	 * User meta: the member's Atria points, saved by Supabase when an order syncs or Atria syncs to the store
	 * (and by our own lookup).
	 * Balance = allocation - redemption.
	 */
	const USER_ATRIA_BALANCE           = 'atria_loyalty_points';
	const USER_ATRIA_ALLOCATION_POINTS = 'atria_allocation_points';
	const USER_ATRIA_REDEMPTION_POINTS = 'atria_redemption_points';

	/**
	 * User meta: when the customer submitted the loyalty form (timestamp), while it is being synced.
	 * Removed when the sync finishes or gives up.
	 */
	const USER_LOYALTY_PENDING = ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_pending';

	/**
	 * User meta: 'yes' once the member's existing Atria balance was checked for the loyalty log
	 * (after signup, or the first time the Loyalty page shows them), so the "points imported" row is only added once.
	 */
	const USER_POINTS_IMPORTED = ATRIA_CONNECTOR_OPTION_PREFIX . 'points_imported';

	/**
	 * Order meta: the Atria customer id the order was synced to. Also marks the order as synced.
	 */
	const ORDER_CUSTOMER_ID = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'customer_id';

	/**
	 * Order meta: the loyalty points the order earns, calculated when it reaches an earn status.
	 */
	const ORDER_EARNED_POINTS = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'earned_points';

	/**
	 * Order meta: 'yes' once the earned points have been sent to Atria (avoid duplicated syncs).
	 */
	const ORDER_POINTS_SYNCED = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'points_synced';

	/**
	 * Order meta: points the customer redeemed at checkout, and the reward amount they got off.
	 * The points are reserved until the order is paid, then sent to Atria.
	 */
	const ORDER_REDEEMED_POINTS = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'redeemed_points';
	const ORDER_REDEEMED_AMOUNT = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'redeemed_amount';

	/**
	 * Order meta: 'yes' once the customer ticked "Join our loyalty program" at checkout and their signup
	 * was queued, so it's only queued once per order.
	 */
	const ORDER_LOYALTY_JOIN = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'loyalty_join';

	/**
	 * Order meta: 'yes' once the redeemed points have been sent to Atria (avoid duplicated syncs).
	 */
	const ORDER_REDEMPTION_SYNCED = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'redemption_synced';

	/**
	 * Order meta: 'yes' when the order reached a release status (release_on_statuses) before the
	 * redemption was sent, so the reserved points were given back.
	 */
	const ORDER_REDEMPTION_RELEASED = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'redemption_released';

	/**
	 * Order meta: the points to send to Atria in this sync,
	 * as AllocationPoints and RedemptionPoints.
	 */
	const ORDER_SEND_ALLOCATION_POINTS = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'allocation_points';
	const ORDER_SEND_REDEMPTION_POINTS = '_' . ATRIA_CONNECTOR_OPTION_PREFIX . 'redemption_points';
}
