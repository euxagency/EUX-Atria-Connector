<?php
/**
 * "Join our loyalty program" checkbox at checkout: who sees it, and the signup queued from the order.
 *
 * @package Atria_Connector
 */

class LoyaltyCheckoutTest extends Test_Case {

	const USER_ID = 7;
	const EMAIL   = 'member@example.test';

	private $loyalty;

	protected function setUp(): void {
		parent::setUp();
		$this->loyalty = new Atria_Connector_Loyalty_Public();
		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => true, 'guest_user_loyalty_signup' => false ) );
		Fake_WP::$users                 = array( self::USER_ID );
		Fake_WP::$emails[ self::EMAIL ] = self::USER_ID;
	}

	protected function tearDown(): void {
		unset( $_POST[ Atria_Connector_Loyalty_Checkout::CLASSIC_FIELD ] );
		parent::tearDown();
	}

	private function order( $customer_id = self::USER_ID, array $billing = array() ) {
		return new Fake_Order(
			501,
			array(
				'customer_id' => $customer_id,
				'billing'     => array_merge(
					array(
						'first_name' => 'Jo',
						'last_name'  => 'Bloggs',
						'email'      => 'billing@example.test',
						'phone'      => '0400 000 000',
						'address_1'  => '1 Main St',
						'city'       => 'Sydney',
						'state'      => 'NSW',
						'postcode'   => '2000',
					),
					$billing
				),
			)
		);
	}

	/** The customer data queued for the background signup. */
	private function queued() {
		$this->assertCount( 1, Fake_WP::$scheduled, 'One signup job queued.' );
		$sync_id = Fake_WP::$scheduled[0]['args'][0];
		return Fake_WP::$transients[ Atria_Connector_Loyalty_Public::SYNC_DATA_PREFIX . $sync_id ];
	}

	/* ---------- Who sees the checkbox ---------- */

	public function test_a_customer_who_is_not_a_member_sees_it() {
		$this->assertTrue( $this->loyalty->can_join_at_checkout( self::USER_ID ) );
	}

	public function test_not_shown_when_the_setting_is_off_or_missing() {
		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => false ) );
		$this->assertFalse( $this->loyalty->can_join_at_checkout( self::USER_ID ) );

		$this->settings( array( 'loyalty_enabled' => true ) );
		$this->assertFalse( $this->loyalty->can_join_at_checkout( self::USER_ID ) );
	}

	public function test_not_shown_when_loyalty_is_off() {
		$this->settings( array( 'loyalty_enabled' => false, 'checkout_checkbox' => true ) );

		$this->assertFalse( $this->loyalty->can_join_at_checkout( self::USER_ID ) );
	}

	public function test_not_shown_to_a_member() {
		Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_BARCODE ] = 'B1';

		$this->assertFalse( $this->loyalty->can_join_at_checkout( self::USER_ID ) );
	}

	public function test_not_shown_while_a_signup_is_pending() {
		Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_LOYALTY_PENDING ] = time();

		$this->assertFalse( $this->loyalty->can_join_at_checkout( self::USER_ID ) );
	}

	public function test_guests_only_when_guest_signups_are_allowed() {
		$this->assertFalse( $this->loyalty->can_join_at_checkout( 0 ) );

		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => true, 'guest_user_loyalty_signup' => true ) );
		$this->assertTrue( $this->loyalty->can_join_at_checkout( 0 ) );
	}

	/* ---------- Joining from the order ---------- */

	public function test_a_customer_joins_with_their_account_email_and_billing_details() {
		Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_DATE_OF_BIRTH ] = '1990-05-01';
		$order = $this->order();

		$this->assertTrue( $this->loyalty->join_from_order( $order ) );

		$data = $this->queued();
		$this->assertSame( self::USER_ID, $data['user_id'] );
		$this->assertSame( self::EMAIL, $data['customer']['email'], 'The account email, as on the form.' );
		$this->assertSame( array( 'Jo', 'Bloggs', '0400 000 000', '1 Main St', '', 'Sydney', 'NSW', '2000', '1990-05-01' ), array(
			$data['customer']['first_name'],
			$data['customer']['last_name'],
			$data['customer']['phone'],
			$data['customer']['address_1'],
			$data['customer']['address_2'],
			$data['customer']['city'],
			$data['customer']['state'],
			$data['customer']['postcode'],
			$data['customer']['date_of_birth'],
		) );
		$this->assertSame( 'yes', $order->meta[ Atria_Connector_Meta::ORDER_LOYALTY_JOIN ] );
		$this->assertCount( 1, $order->notes );
		$this->assertNotEmpty( Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_LOYALTY_PENDING ], 'The Loyalty page shows the signup as pending.' );
	}

	public function test_only_once_per_order() {
		$order = $this->order();

		$this->loyalty->join_from_order( $order );
		$this->assertFalse( $this->loyalty->join_from_order( $order ) );

		$this->assertCount( 1, Fake_WP::$scheduled );
	}

	public function test_a_guest_joins_with_the_billing_email() {
		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => true, 'guest_user_loyalty_signup' => true ) );

		$this->assertTrue( $this->loyalty->join_from_order( $this->order( 0, array( 'email' => 'guest@example.test' ) ) ) );

		$data = $this->queued();
		$this->assertSame( 0, $data['user_id'] );
		$this->assertSame( 'guest@example.test', $data['customer']['email'] );
		$this->assertSame( '', $data['customer']['date_of_birth'] );
	}

	public function test_a_guest_order_cannot_sign_up_an_accounts_email() {
		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => true, 'guest_user_loyalty_signup' => true ) );

		$this->assertFalse( $this->loyalty->join_from_order( $this->order( 0, array( 'email' => self::EMAIL ) ) ) );
		$this->assertSame( array(), Fake_WP::$scheduled );
	}

	public function test_nothing_is_queued_when_the_setting_was_turned_off_after_the_page_was_shown() {
		$this->settings( array( 'loyalty_enabled' => true, 'checkout_checkbox' => false ) );

		$this->assertFalse( $this->loyalty->join_from_order( $this->order() ) );
		$this->assertSame( array(), Fake_WP::$scheduled );
	}

	/* ---------- Block checkout ---------- */

	public function test_the_block_checkout_joins_only_when_ticked() {
		$checkout = new Atria_Connector_Loyalty_Checkout( $this->loyalty );
		$key      = '_wc_other/' . Atria_Connector_Loyalty_Checkout::BLOCK_FIELD_ID;

		$checkout->join_from_block_order( new Fake_Order( 501, array( 'customer_id' => self::USER_ID, 'meta' => array( $key => '0' ) ) ) );
		$this->assertSame( array(), Fake_WP::$scheduled, 'Not ticked.' );

		$checkout->join_from_block_order( new Fake_Order( 502, array( 'customer_id' => self::USER_ID, 'meta' => array( $key => '1' ) ) ) );
		$this->assertCount( 1, Fake_WP::$scheduled );
	}

	/* ---------- Classic checkout ---------- */

	public function test_the_classic_checkout_joins_only_when_ticked() {
		$checkout = new Atria_Connector_Loyalty_Checkout( $this->loyalty );

		$checkout->join_from_classic_order( 501, array(), $this->order() );
		$this->assertSame( array(), Fake_WP::$scheduled, 'Not ticked.' );

		$_POST[ Atria_Connector_Loyalty_Checkout::CLASSIC_FIELD ] = '1';
		$checkout->join_from_classic_order( 501, array(), $this->order() );
		$this->assertCount( 1, Fake_WP::$scheduled );
	}
}
