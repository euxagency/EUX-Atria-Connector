<?php
/**
 * Order sync: queueing, which statuses send, earned and redeemed points, the per-order lock,
 * and what is saved after the transaction.
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\Attributes\DataProvider;

class OrderSyncTest extends Test_Case {

	const ORDER_ID = 100;
	const USER_ID  = 7;

	private $orders;

	protected function setUp(): void {
		parent::setUp();
		$this->orders = new Atria_Connector_Orders();
	}

	/** A connected store with order sync at processing and points at completed (1 point per $10). */
	private function store( array $overrides = array() ) {
		$this->connect();
		$this->settings(
			array_merge(
				array(
					'allowed_order_statuses' => array( 'wc-processing' ),
					'loyalty_enabled'        => true,
					'earn_status'            => array( 'wc-completed' ),
					'earn_amount'            => 10,
					'earn_points'            => 1,
					'release_on_statuses'    => array( 'wc-cancelled', 'wc-failed' ),
				),
				$overrides
			)
		);
	}

	private function order( array $args = array() ) {
		$order = new Fake_Order(
			self::ORDER_ID,
			array_merge(
				array(
					'customer_id' => self::USER_ID,
					'items'       => array( new Fake_Order_Item( 50, 5 ), new Fake_Order_Item( 50, 0 ) ),
				),
				$args
			)
		);
		Fake_WP::$orders[ self::ORDER_ID ] = $order;
		return $order;
	}

	private function transaction_ok( $customer_id = 'ATR-1' ) {
		Fake_WP::respond( 200, array( 'customer_id' => $customer_id, 'created' => true ) );
	}

	private function lock_key() {
		return Atria_Connector_Orders::LOCK_PREFIX . self::ORDER_ID;
	}

	/** Record the order's points meta at the moment the transaction is sent. */
	private function capture_points_sent( Fake_Order $order ) {
		$sent = new ArrayObject();
		Fake_WP::$on_request = function () use ( $order, $sent ) {
			$sent['allocation'] = $order->get_meta( Atria_Connector_Meta::ORDER_SEND_ALLOCATION_POINTS );
			$sent['redemption'] = $order->get_meta( Atria_Connector_Meta::ORDER_SEND_REDEMPTION_POINTS );
			$sent['locked']     = array_key_exists( $this->lock_key(), Fake_WP::$options );
		};
		return $sent;
	}

	/* ---------- queue_sync ---------- */

	public function test_nothing_is_queued_when_not_connected() {
		$this->order();

		$this->orders->queue_sync( self::ORDER_ID, 'pending', 'processing' );

		$this->assertSame( array(), Fake_WP::$scheduled );
	}

	public function test_a_status_change_queues_one_async_sync() {
		$this->store();
		$this->order();

		$this->orders->queue_sync( '100', 'pending', 'processing' );

		$this->assertSame(
			array( array( 'fn' => 'async', 'hook' => Atria_Connector_Orders::SYNC_HOOK, 'args' => array( 100, 'processing' ) ) ),
			Fake_WP::$scheduled
		);
		$this->assertSame( array(), Fake_WP::$requests, 'The sync runs later, not during the status change.' );
	}

	public function test_a_sync_already_queued_for_the_same_status_is_not_queued_again() {
		$this->store();
		$this->order();
		Fake_WP::$has_scheduled = true;

		$this->orders->queue_sync( self::ORDER_ID, 'pending', 'processing' );

		$this->assertSame( array(), Fake_WP::$scheduled );
	}

	/* ---------- Redeemed points given back ---------- */

	public function test_reserved_points_are_given_back_at_a_release_status() {
		$this->store();
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_REDEEMED_POINTS => 50 ) ) );

		$this->orders->queue_sync( self::ORDER_ID, 'pending', 'cancelled' );

		$this->assertSame( 'yes', $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED ) );
		$this->assertSame( array( 'Loyalty: 50 redeemed points given back (order not paid).' ), $order->notes );
	}

	public function test_reserved_points_are_kept_at_other_statuses() {
		$this->store();
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_REDEEMED_POINTS => 50 ) ) );

		$this->orders->queue_sync( self::ORDER_ID, 'pending', 'on-hold' );

		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED ) );
	}

	public function test_points_already_sent_to_atria_are_not_given_back() {
		$this->store();
		$order = $this->order(
			array(
				'meta' => array(
					Atria_Connector_Meta::ORDER_REDEEMED_POINTS   => 50,
					Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED => 'yes',
				),
			)
		);

		$this->orders->queue_sync( self::ORDER_ID, 'completed', 'cancelled' );

		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED ) );
		$this->assertSame( array(), $order->notes );
	}

	/* ---------- sync_order: when nothing is sent ---------- */

	public function test_a_missing_order_does_nothing() {
		$this->store();

		$this->orders->sync_order( 999, 'processing' );

		$this->assertSame( array(), Fake_WP::$requests );
		$this->assertSame( array(), Fake_WP::$logs );
	}

	public function test_without_store_settings_the_order_is_not_synced_and_logged() {
		$this->order();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array( 'Order #100: No store settings available, not synced.' ), Fake_WP::logged( 'error' ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	#[DataProvider( 'ignored_statuses' )]
	public function test_statuses_that_are_not_allowed_earn_or_paid_are_skipped( $status ) {
		$this->store();
		$this->order();

		$this->orders->sync_order( self::ORDER_ID, $status );

		$this->assertSame( array(), Fake_WP::$requests );
		$this->assertStringContainsString( 'not synced', Fake_WP::logged( 'debug' )[0] );
	}

	public static function ignored_statuses() {
		return array(
			'pending'   => array( 'pending' ),
			'on-hold'   => array( 'on-hold' ),
			'refunded'  => array( 'wc-refunded' ),
			'cancelled' => array( 'cancelled' ),
		);
	}

	public function test_an_order_already_synced_with_no_points_sends_nothing() {
		$this->store();
		$this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_CUSTOMER_ID => 'ATR-1' ) ) );

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array(), Fake_WP::$requests );
		$this->assertContains( 'Order #100: Customer and points already synced, nothing to send.', Fake_WP::logged( 'debug' ) );
	}

	/* ---------- Customer sync ---------- */

	public function test_an_allowed_status_sends_the_order_and_saves_the_atria_customer() {
		$this->store();
		$order = $this->order();
		$this->transaction_ok( 'ATR-1' );

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array( 'order_id' => 100 ), Fake_WP::request_body( 0 ) );
		$this->assertSame( 'ATR-1', $order->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID ) );
		$this->assertSame( 'ATR-1', Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_CUSTOMER_ID ] );
		$this->assertSame( array( 'Customer synced to Atria (Atria customer ID ATR-1).' ), $order->notes );
	}

	public function test_the_wc_prefix_is_ignored_on_both_the_status_and_the_settings() {
		$this->store( array( 'allowed_order_statuses' => array( 'processing' ) ) );
		$this->order();
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'wc-processing' );

		$this->assertCount( 1, Fake_WP::$requests );
	}

	public function test_a_guest_order_saves_no_user_meta() {
		$this->store();
		$this->order( array( 'customer_id' => 0 ) );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array(), Fake_WP::$user_meta );
	}

	public function test_a_response_without_a_customer_id_is_logged_and_nothing_is_saved() {
		$this->store();
		$order = $this->order();
		Fake_WP::respond( 200, array( 'created' => false ) );

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID ) );
		$this->assertContains( 'Order #100: Transaction returned no customer_id.', Fake_WP::logged( 'error' ) );
	}

	public function test_a_failed_transaction_adds_a_note_releases_the_lock_and_can_be_retried() {
		$this->store();
		$order = $this->order();
		Fake_WP::respond( 502, array( 'message' => 'Atria is down' ) );

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array( 'Atria sync failed: Atria is down' ), $order->notes );
		$this->assertContains( 'Order #100: Transaction failed: Atria is down', Fake_WP::logged( 'error' ) );
		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID ) );
		$this->assertArrayNotHasKey( $this->lock_key(), Fake_WP::$options );

		// The next status change tries again.
		$this->transaction_ok();
		$this->orders->sync_order( self::ORDER_ID, 'processing' );
		$this->assertSame( 'ATR-1', $order->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID ) );
	}

	/* ---------- Earned points ---------- */

	public function test_an_earn_status_calculates_sends_and_marks_the_points() {
		$this->store();
		$order = $this->order(); // $105 incl. tax at $10 a point: 10 points.
		$sent  = $this->capture_points_sent( $order );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertSame( 10, $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ) );
		$this->assertSame( 10, $sent['allocation'], 'The points are on the order while it is sent.' );
		$this->assertTrue( $sent['locked'], 'The order is locked while it is sent.' );
		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_SEND_ALLOCATION_POINTS ), 'Removed again after sending.' );
		$this->assertSame( 'yes', $order->get_meta( Atria_Connector_Meta::ORDER_POINTS_SYNCED ) );
		$this->assertContains( 'Loyalty: 10 points earned.', $order->notes );
		$this->assertSame( array( self::USER_ID ), Fake_WP::$cleared_cache );
	}

	public function test_points_are_not_sent_twice() {
		$this->store();
		$this->order();
		$this->transaction_ok();
		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		// The same status again (e.g. the job ran twice): already sent, nothing to do.
		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertCount( 1, Fake_WP::$requests );
	}

	public function test_points_are_calculated_once_and_not_changed_by_a_later_status() {
		$this->store( array( 'earn_status' => array( 'processing', 'completed' ) ) );
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_EARNED_POINTS => 3 ) ) );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertSame( 3, $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ) );
	}

	public function test_no_points_when_loyalty_is_off() {
		$this->store( array( 'loyalty_enabled' => false ) );
		$order = $this->order();

		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	#[DataProvider( 'point_maths' )]
	public function test_the_points_maths( $items, $discount, $discount_tax, $earn_amount, $earn_points, $expected ) {
		$this->store( array( 'earn_amount' => $earn_amount, 'earn_points' => $earn_points ) );
		$order = $this->order(
			array(
				'items'          => $items,
				'discount_total' => $discount,
				'discount_tax'   => $discount_tax,
			)
		);
		if ( $expected > 0 ) {
			$this->transaction_ok();
		}

		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertSame( $expected, $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ) );
	}

	public static function point_maths() {
		$item = fn( $subtotal, $tax = 0 ) => new Fake_Order_Item( $subtotal, $tax );

		return array(
			'tax is included'                   => array( array( $item( 90, 9 ) ), 0, 0, 10, 1, 9 ),
			'part dollars round down'           => array( array( $item( 19.99 ) ), 0, 0, 10, 1, 1 ),
			'exactly on the boundary'           => array( array( $item( 19.99, 0.01 ) ), 0, 0, 10, 1, 2 ),
			'float maths does not lose a point' => array( array( $item( 0.1 ), $item( 0.2 ), $item( 29.7 ) ), 0, 0, 10, 1, 3 ),
			'coupons and their tax come off'    => array( array( $item( 100, 10 ) ), 20, 2, 10, 1, 8 ),
			'more points per step'              => array( array( $item( 25 ) ), 0, 0, 5, 2, 10 ),
			'discount above the total: 0'       => array( array( $item( 10 ) ), 50, 0, 10, 1, 0 ),
			'no earn amount: 0'                 => array( array( $item( 100 ) ), 0, 0, 0, 1, 0 ),
			'no earn points: 0'                 => array( array( $item( 100 ) ), 0, 0, 10, 0, 0 ),
			'an empty order: 0'                 => array( array(), 0, 0, 10, 1, 0 ),
		);
	}

	/* ---------- Redeemed points ---------- */

	public function test_redeemed_points_are_sent_once_the_order_is_paid() {
		$this->store( array( 'allowed_order_statuses' => array(), 'loyalty_enabled' => false ) );
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_REDEEMED_POINTS => 40 ) ) );
		$sent  = $this->capture_points_sent( $order );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( 40, $sent['redemption'] );
		$this->assertSame( '', $sent['allocation'] );
		$this->assertSame( 'yes', $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED ) );
		$this->assertContains( 'Loyalty: 40 points redeemed.', $order->notes );
		$this->assertSame( array( self::USER_ID ), Fake_WP::$cleared_cache );
	}

	public function test_redeemed_points_wait_while_the_order_is_unpaid() {
		$this->store( array( 'allowed_order_statuses' => array( 'on-hold' ) ) );
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_REDEEMED_POINTS => 40 ) ) );
		$sent  = $this->capture_points_sent( $order );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'on-hold' );

		$this->assertSame( '', $sent['redemption'], 'The customer is synced, but not the redemption.' );
		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_REDEMPTION_SYNCED ) );
	}

	public function test_given_back_points_are_never_sent() {
		$this->store( array( 'allowed_order_statuses' => array() ) );
		$this->order(
			array(
				'meta' => array(
					Atria_Connector_Meta::ORDER_REDEEMED_POINTS     => 40,
					Atria_Connector_Meta::ORDER_REDEMPTION_RELEASED => 'yes',
				),
			)
		);

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_earned_and_redeemed_points_go_in_the_same_transaction() {
		$this->store( array( 'earn_status' => array( 'processing' ) ) );
		$order = $this->order( array( 'meta' => array( Atria_Connector_Meta::ORDER_REDEEMED_POINTS => 40 ) ) );
		$sent  = $this->capture_points_sent( $order );
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertCount( 1, Fake_WP::$requests );
		$this->assertSame( 10, $sent['allocation'] );
		$this->assertSame( 40, $sent['redemption'] );
	}

	public function test_a_failed_transaction_leaves_the_points_unsent_for_next_time() {
		$this->store();
		$order = $this->order();
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$this->orders->sync_order( self::ORDER_ID, 'completed' );

		$this->assertSame( 10, $order->get_meta( Atria_Connector_Meta::ORDER_EARNED_POINTS ), 'Calculated and kept.' );
		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_POINTS_SYNCED ) );
		$this->assertSame( '', $order->get_meta( Atria_Connector_Meta::ORDER_SEND_ALLOCATION_POINTS ) );
		$this->assertSame( array(), Fake_WP::$cleared_cache );
	}

	/* ---------- The per-order lock ---------- */

	public function test_a_locked_order_is_tried_again_in_two_minutes() {
		$this->store();
		$this->order();
		Fake_WP::$options[ $this->lock_key() ] = time();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertSame( array(), Fake_WP::$requests );
		$this->assertSame( 'single', Fake_WP::$scheduled[0]['fn'] );
		$this->assertSame( array( 100, 'processing' ), Fake_WP::$scheduled[0]['args'] );
		$this->assertEqualsWithDelta( 120, Fake_WP::$scheduled[0]['delay'], 2 );
	}

	public function test_a_lock_left_by_a_job_that_died_is_taken_over() {
		$this->store();
		$this->order();
		Fake_WP::$options[ $this->lock_key() ] = time() - 6 * 60;
		$this->transaction_ok();

		$this->orders->sync_order( self::ORDER_ID, 'processing' );

		$this->assertCount( 1, Fake_WP::$requests );
		$this->assertArrayNotHasKey( $this->lock_key(), Fake_WP::$options, 'Released after the sync.' );
	}
}
