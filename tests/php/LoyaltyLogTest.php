<?php
/**
 * Loyalty log: adding rows, the Loyalty page's tabs and pages, the earn and reward maths,
 * the REST API that adds rows, and its API token.
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\Attributes\DataProvider;

class LoyaltyLogTest extends Test_Case {

	const USER_ID = 7;
	const EMAIL   = 'jo@example.test';

	private function rows() {
		return array_values( $this->loyalty_log->rows );
	}

	private function add( array $entry ) {
		return Atria_Connector_Loyalty_Log::add(
			array_merge(
				array(
					'user_id'           => self::USER_ID,
					'email'             => self::EMAIL,
					'earned_activity'   => 'Order #100',
					'redeemed_activity' => 'Order #100',
				),
				$entry
			)
		);
	}

	private function create( array $params ) {
		return Atria_Connector_Loyalty_Log::create_from_request( new WP_REST_Request( $params ) );
	}

	private function member_exists() {
		Fake_WP::$emails[ self::EMAIL ] = self::USER_ID;
	}

	/* ---------- Adding rows ---------- */

	public function test_earned_only_is_one_row() {
		$rows = $this->add( array( 'points_earned' => 10, 'balance' => 110 ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 10, $rows[0]['points_earned'] );
		$this->assertSame( 0, $rows[0]['points_redeemed'] );
		$this->assertSame( 110, $rows[0]['balance'] );
		$this->assertSame( 1, $rows[0]['id'] );
	}

	public function test_earned_and_redeemed_are_two_rows_earned_first_with_the_balance_before_the_redemption() {
		$rows = $this->add( array( 'points_earned' => 10, 'points_redeemed' => 40, 'balance' => 70 ) );

		$this->assertCount( 2, $rows );
		$this->assertSame( array( 10, 0, 110 ), array( $rows[0]['points_earned'], $rows[0]['points_redeemed'], $rows[0]['balance'] ) );
		$this->assertSame( array( 0, 40, 70 ), array( $rows[1]['points_earned'], $rows[1]['points_redeemed'], $rows[1]['balance'] ) );
		$this->assertLessThan( $rows[1]['id'], $rows[0]['id'], 'The redemption is the later row, so it shows first.' );
	}

	public function test_an_unknown_balance_stays_unknown_on_both_rows() {
		$rows = $this->add( array( 'points_earned' => 10, 'points_redeemed' => 40, 'balance' => null ) );

		$this->assertNull( $rows[0]['balance'] );
		$this->assertNull( $rows[1]['balance'] );
	}

	public function test_no_points_is_no_rows() {
		$this->assertSame( array(), $this->add( array( 'points_earned' => 0, 'points_redeemed' => -5 ) ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_activity_is_plain_text_and_kept_to_the_column_length() {
		$rows = $this->add( array( 'points_earned' => 1, 'earned_activity' => '<b>Bonus</b> ' . str_repeat( 'x', 300 ) ) );

		$this->assertStringStartsWith( 'Bonus x', $rows[0]['activity'] );
		$this->assertSame( Atria_Connector_Loyalty_Log::ACTIVITY_MAX_LENGTH, strlen( $rows[0]['activity'] ) );
	}

	public function test_created_at_defaults_to_now_in_gmt() {
		$rows = $this->add( array( 'points_earned' => 1 ) );

		$this->assertEqualsWithDelta( time(), strtotime( $rows[0]['created_at'] . ' UTC' ), 5 );
	}

	/* ---------- Importing an existing balance ---------- */

	public function test_an_existing_balance_is_imported_once() {
		$rows = Atria_Connector_Loyalty_Log::add_import( self::USER_ID, self::EMAIL, array( 'balance' => 350 ) );

		$this->assertSame( 'Points imported from existing loyalty account', $rows[0]['activity'] );
		$this->assertSame( 350, $rows[0]['balance'] );
		$this->assertSame( array(), Atria_Connector_Loyalty_Log::add_import( self::USER_ID, self::EMAIL, array( 'balance' => 350 ) ) );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_no_import_when_the_member_already_has_history() {
		$this->add( array( 'points_earned' => 10, 'balance' => 360 ) ); // e.g. Supabase sent an in-store row first.

		$this->assertSame( array(), Atria_Connector_Loyalty_Log::add_import( self::USER_ID, self::EMAIL, array( 'balance' => 360 ) ) );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( 'yes', Fake_WP::$user_meta[ self::USER_ID ][ Atria_Connector_Meta::USER_POINTS_IMPORTED ], 'Not checked again.' );
	}

	public function test_no_import_without_a_balance_or_a_member() {
		$this->assertSame( array(), Atria_Connector_Loyalty_Log::add_import( self::USER_ID, self::EMAIL, array( 'balance' => null ) ) );
		$this->assertSame( array(), Atria_Connector_Loyalty_Log::add_import( self::USER_ID, self::EMAIL, null ) );
		$this->assertSame( array(), Atria_Connector_Loyalty_Log::add_import( 0, self::EMAIL, array( 'balance' => 50 ) ) );
		$this->assertArrayNotHasKey( self::USER_ID, Fake_WP::$user_meta, 'Tried again next time.' );
	}

	/* ---------- Tabs and pages ---------- */

	private function history() {
		$this->add( array( 'points_earned' => 10, 'created_at' => '2026-11-01 10:00:00' ) );
		$this->add( array( 'points_redeemed' => 40, 'created_at' => '2026-11-10 10:00:00' ) );
		$this->add( array( 'points_earned' => 5, 'points_redeemed' => 20, 'created_at' => '2026-11-20 10:00:00' ) );
		$this->add( array( 'points_earned' => 99, 'user_id' => 8, 'created_at' => '2026-11-21 10:00:00' ) ); // Someone else.
	}

	public function test_a_page_is_the_members_rows_latest_first() {
		$this->history();

		$page = Atria_Connector_Loyalty_Log::page( self::USER_ID, 'all', 10, 0 );

		$this->assertSame( array( 20, 5, 40, 10 ), array_map( fn( $r ) => $r['points_earned'] + $r['points_redeemed'], $page ) );
	}

	#[DataProvider( 'tabs' )]
	public function test_tabs_filter_and_count( $tab, $count ) {
		$this->history();

		$this->assertSame( $count, Atria_Connector_Loyalty_Log::count( self::USER_ID, $tab ) );
		$this->assertCount( $count, Atria_Connector_Loyalty_Log::page( self::USER_ID, $tab, 10, 0 ) );
	}

	public static function tabs() {
		return array(
			'all'                  => array( 'all', 4 ),
			'earned'               => array( 'earned', 2 ),
			'redeemed'             => array( 'redeemed', 2 ),
			'an unknown tab: all'  => array( 'everything', 4 ),
		);
	}

	public function test_paging() {
		$this->history();

		$this->assertCount( 3, Atria_Connector_Loyalty_Log::page( self::USER_ID, 'all', 3, 0 ) );
		$this->assertCount( 1, Atria_Connector_Loyalty_Log::page( self::USER_ID, 'all', 3, 3 ) );
		$this->assertCount( 1, Atria_Connector_Loyalty_Log::page( self::USER_ID, 'all', 0, 0 ), 'At least one row a page.' );
	}

	public function test_earned_since_counts_only_the_members_earned_points_from_then() {
		$this->history();

		$this->assertSame( 15, Atria_Connector_Loyalty_Log::earned_since( self::USER_ID, '2026-11-01 00:00:00' ) );
		$this->assertSame( 5, Atria_Connector_Loyalty_Log::earned_since( self::USER_ID, '2026-11-15 00:00:00' ) );
		$this->assertSame( 0, Atria_Connector_Loyalty_Log::earned_since( self::USER_ID, '2026-12-01 00:00:00' ) );
	}

	/* ---------- Earn and reward ratio ---------- */

	private function program( array $settings = array() ) {
		return Atria_Connector_Loyalty_Log::program(
			array_merge( array( 'earn_amount' => 1, 'earn_points' => 1, 'redeem_points' => 400, 'redeem_reward' => 10 ), $settings )
		);
	}

	public function test_program_reads_the_settings() {
		$this->assertSame(
			array( 'earn_amount' => 1.0, 'earn_points' => 1, 'redeem_points' => 400, 'redeem_reward' => 10.0, 'whole_rewards_only' => false ),
			$this->program()
		);
	}

	public function test_program_with_no_settings_is_all_zero() {
		$program = Atria_Connector_Loyalty_Log::program( null );

		$this->assertSame( 0, $program['redeem_points'] );
		$this->assertSame( 0.0, $program['earn_amount'] );
	}

	#[DataProvider( 'worths' )]
	public function test_worth( $balance, $whole_only, $expected ) {
		$this->assertSame( $expected, Atria_Connector_Loyalty_Log::worth( $balance, $this->program( array( 'whole_rewards_only' => $whole_only ) ) ) );
	}

	public static function worths() {
		return array(
			'400 points is $10'                     => array( 400, false, 10.0 ),
			'each point is 2.5c, rounded down'      => array( 95, false, 2.37 ),
			'whole rewards only: 950 is two'        => array( 950, true, 20.0 ),
			'whole rewards only: under one is $0'   => array( 399, true, 0.0 ),
			'nothing'                               => array( 0, false, 0.0 ),
			'a negative balance is worth nothing'   => array( -50, false, 0.0 ),
		);
	}

	public function test_worth_with_no_reward_set_is_zero() {
		$this->assertSame( 0.0, Atria_Connector_Loyalty_Log::worth( 500, $this->program( array( 'redeem_points' => 0 ) ) ) );
	}

	#[DataProvider( 'points_to_next' )]
	public function test_points_to_next( $balance, $expected ) {
		$this->assertSame( $expected, Atria_Connector_Loyalty_Log::points_to_next( $balance, $this->program() ) );
	}

	public static function points_to_next() {
		return array(
			'none yet: a whole reward'  => array( 0, 400 ),
			'some'                      => array( 150, 250 ),
			'exactly one reward: ready' => array( 400, 0 ),
			'past one'                  => array( 450, 350 ),
			'negative counts as none'   => array( -10, 400 ),
		);
	}

	public function test_points_to_next_with_no_reward_set_is_null() {
		$this->assertNull( Atria_Connector_Loyalty_Log::points_to_next( 100, $this->program( array( 'redeem_reward' => 0 ) ) ) );
	}

	/* ---------- REST API ---------- */

	public function test_the_api_adds_rows_and_returns_them() {
		$this->member_exists();

		$response = $this->create(
			array(
				'email'           => self::EMAIL,
				'points_earned'   => 25,
				'points_redeemed' => '400',
				'balance'         => 130,
				'activity'        => 'In-store purchase',
				'created_at'      => '2026-11-25T10:30:00+10:00',
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$rows = $response->get_data()['data']['logs'];
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'In-store purchase', 'In-store purchase' ), array_column( $rows, 'activity' ) );
		$this->assertSame( array( 530, 130 ), array_column( $rows, 'balance' ) );
		$this->assertSame( '2026-11-25 00:30:00', $rows[0]['created_at'], 'Stored in GMT.' );
		$this->assertSame( Atria_Connector_Loyalty_Log::SOURCE_API, $rows[0]['source'] );
		$this->assertNull( $rows[0]['order_id'] );
		$this->assertCount( 2, $this->rows() );
	}

	public function test_the_request_is_logged_exactly_as_sent() {
		$this->member_exists();
		$sent = array( 'email' => self::EMAIL, 'points_earned' => 90, 'points_redeemed' => 280, 'balance' => -190, 'activity' => 'Order #142138', 'order_id' => 142138 );

		$this->create( $sent );

		$entry = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'info' === $e['level'] ) )[0];
		$this->assertSame( 'Loyalty log API request: 2 row(s) added.', $entry['message'] );
		$this->assertSame( array( 'request' => $sent ), $entry['context'], 'What was sent, not the rows worked out from it.' );
	}

	public function test_a_refused_request_is_logged_with_what_was_sent() {
		$sent = array( 'email' => 'nobody@example.test', 'points_earned' => 5 );

		$this->create( $sent );

		$entry = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'warning' === $e['level'] ) )[0];
		$this->assertSame( 'Loyalty log API request refused: No customer account has this email.', $entry['message'] );
		$this->assertSame( array( 'request' => $sent ), $entry['context'] );
	}

	public function test_the_api_clears_the_members_cached_balance() {
		$this->member_exists();

		$this->create( array( 'email' => self::EMAIL, 'points_earned' => 5, 'balance' => 5 ) );

		$this->assertSame( array( self::USER_ID ), Fake_WP::$cleared_cache );
		$this->assertSame( array(), Atria_Connector_Loyalty_Members::$looked_up, 'A balance was given, so Atria is not asked.' );
	}

	public function test_without_a_balance_the_api_looks_it_up_in_atria() {
		$this->member_exists();
		Fake_WP::$member = array( 'balance' => 205 );

		$rows = $this->create( array( 'email' => self::EMAIL, 'points_earned' => 5 ) )->get_data()['data']['logs'];

		$this->assertSame( array( self::USER_ID ), Atria_Connector_Loyalty_Members::$looked_up );
		$this->assertSame( array( self::USER_ID ), Atria_Connector_Loyalty_Members::$fresh, 'From Atria, not the saved points.' );
		$this->assertSame( 205, $rows[0]['balance'] );
	}

	public function test_without_a_balance_and_atria_unreachable_the_balance_is_unknown() {
		$this->member_exists();
		Fake_WP::$member = array( 'balance' => null );

		$rows = $this->create( array( 'email' => self::EMAIL, 'points_earned' => 5 ) )->get_data()['data']['logs'];

		$this->assertNull( $rows[0]['balance'] );
	}

	public function test_the_api_default_activity() {
		$this->member_exists();

		$rows = $this->create( array( 'email' => self::EMAIL, 'points_earned' => 5, 'points_redeemed' => 400, 'balance' => 0 ) )->get_data()['data']['logs'];

		$this->assertSame( array( 'Points earned', 'Points redeemed' ), array_column( $rows, 'activity' ) );
	}

	public function test_the_api_keeps_an_order_id() {
		$this->member_exists();

		$rows = $this->create( array( 'email' => self::EMAIL, 'points_earned' => 5, 'balance' => 5, 'order_id' => '321' ) )->get_data()['data']['logs'];

		$this->assertSame( 321, $rows[0]['order_id'] );
	}

	#[DataProvider( 'bad_requests' )]
	public function test_bad_requests_add_nothing( $params, $code, $status ) {
		$this->member_exists();

		$this->assertRestError( $code, $status, $this->create( $params ) );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array(), Fake_WP::$cleared_cache );
	}

	public static function bad_requests() {
		return array(
			'no email'                  => array( array( 'points_earned' => 5 ), 'atria_connector_invalid_email', 400 ),
			'not an email'              => array( array( 'email' => 'jo', 'points_earned' => 5 ), 'atria_connector_invalid_email', 400 ),
			'no points'                 => array( array( 'email' => self::EMAIL ), 'atria_connector_no_points', 400 ),
			'zero points'               => array( array( 'email' => self::EMAIL, 'points_earned' => 0, 'points_redeemed' => '0' ), 'atria_connector_no_points', 400 ),
			'negative points'           => array( array( 'email' => self::EMAIL, 'points_earned' => -5 ), 'atria_connector_invalid_points', 400 ),
			'part points'               => array( array( 'email' => self::EMAIL, 'points_redeemed' => 2.5 ), 'atria_connector_invalid_points', 400 ),
			'text points'               => array( array( 'email' => self::EMAIL, 'points_earned' => 'ten' ), 'atria_connector_invalid_points', 400 ),
			'text balance'              => array( array( 'email' => self::EMAIL, 'points_earned' => 5, 'balance' => 'lots' ), 'atria_connector_invalid_balance', 400 ),
			'not a date'                => array( array( 'email' => self::EMAIL, 'points_earned' => 5, 'created_at' => 'yesterday-ish' ), 'atria_connector_invalid_date', 400 ),
			'no account with the email' => array( array( 'email' => 'someone@example.test', 'points_earned' => 5 ), 'atria_connector_customer_not_found', 404 ),
		);
	}

	public function test_a_negative_balance_is_allowed() {
		$this->member_exists();

		$rows = $this->create( array( 'email' => self::EMAIL, 'points_redeemed' => 50, 'balance' => '-10' ) )->get_data()['data']['logs'];

		$this->assertSame( -10, $rows[0]['balance'] );
	}

	/* ---------- WooCommerce REST API key ---------- */

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'] );
		parent::tearDown();
	}

	public function test_only_a_user_who_can_manage_woocommerce_can_add() {
		$this->assertTrue( Atria_Connector_Loyalty_Log::can_create() );

		Fake_WP::$can_manage = false;
		$this->assertFalse( Atria_Connector_Loyalty_Log::can_create() );
	}

	#[DataProvider( 'request_uris' )]
	public function test_which_requests_a_woocommerce_key_can_sign_in_to( $uri, $allowed ) {
		$_SERVER['REQUEST_URI'] = $uri;

		$this->assertSame( $allowed, Atria_Connector_Loyalty_Log::allow_woocommerce_keys( false ) );
	}

	public static function request_uris() {
		return array(
			'the route'                    => array( '/wp-json/atria-connector/v1/loyalty-logs', true ),
			'with a trailing slash'        => array( '/wp-json/atria-connector/v1/loyalty-logs/', true ),
			'with a query'                 => array( '/wp-json/atria-connector/v1/loyalty-logs?_locale=user', true ),
			'plain permalinks'             => array( '/?rest_route=/atria-connector/v1/loyalty-logs', true ),
			'plain permalinks, encoded'    => array( '/?rest_route=%2Fatria-connector%2Fv1%2Floyalty-logs', true ),
			'the admin app routes are not' => array( '/wp-json/atria-connector/v1/connection', false ),
			'a longer route is not'        => array( '/wp-json/atria-connector/v1/loyalty-logs-export', false ),
			'a sub path is not'            => array( '/wp-json/atria-connector/v1/loyalty-logs/5', false ),
			'another plugin is not'        => array( '/wp-json/other/v1/loyalty-logs', false ),
		);
	}

	public function test_woocommerce_routes_stay_allowed() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders';

		$this->assertTrue( Atria_Connector_Loyalty_Log::allow_woocommerce_keys( true ) );
	}

	public function test_no_request_uri_is_not_allowed() {
		$this->assertFalse( Atria_Connector_Loyalty_Log::allow_woocommerce_keys( false ) );
	}
}
