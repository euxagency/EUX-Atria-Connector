<?php
/**
 * Sync Activity REST routes: /sync-activity (dashboard counts) and /logs (event log pages).
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\Attributes\DataProvider;

class SyncActivityRoutesTest extends Test_Case {

	/* ---------- Billing plans from the account's "price" ---------- */

	private function price() {
		return array(
			array( 'plan' => 'Starter', 'price' => 99, 'events' => 'Up to 1,000 events' ),
			array( 'plan' => 'Growth', 'price' => 149, 'events' => 'Up to 2,500 events' ),
			array( 'plan' => 'Scale', 'price' => 249, 'events' => 'Up to 5,000 events' ),
			array( 'plan' => 'Enterprise', 'price' => 499, 'events' => 'Over 5,000 events' ),
		);
	}

	public function test_the_plans_come_from_the_accounts_price() {
		$plans = Atria_Connector_Supabase::plans( array( 'price' => $this->price() ) );

		$this->assertSame( array( 'starter', 'growth', 'scale', 'enterprise' ), array_column( $plans, 'key' ) );
		$this->assertSame( array( 1000, 2500, 5000, null ), array_column( $plans, 'limit' ), 'From the events text; the last has no limit.' );
		$this->assertSame( array( 99.0, 149.0, 249.0, 499.0 ), array_column( $plans, 'price' ) );
		$this->assertSame( 'Up to 1,000 events', $plans[0]['events'] );
	}

	public function test_a_sent_limit_is_used_over_the_events_text() {
		$price               = $this->price();
		$price[0]['limit']   = 1200;
		$price[0]['events']  = 'Small stores';

		$this->assertSame( 1200, Atria_Connector_Supabase::plans( array( 'price' => $price ) )[0]['limit'] );
	}

	public function test_unreadable_plans_give_none_so_the_page_uses_its_own() {
		$no_number              = $this->price();
		$no_number[1]['events'] = 'Lots of events';
		$no_price               = $this->price();
		unset( $no_price[2]['price'] );
		$out_of_order            = $this->price();
		$out_of_order[1]['events'] = 'Up to 500 events';

		$this->assertSame( array(), Atria_Connector_Supabase::plans( array( 'price' => $no_number ) ) );
		$this->assertSame( array(), Atria_Connector_Supabase::plans( array( 'price' => $no_price ) ) );
		$this->assertSame( array(), Atria_Connector_Supabase::plans( array( 'price' => $out_of_order ) ) );
		$this->assertSame( array(), Atria_Connector_Supabase::plans( array( 'price' => '' ) ) );
		$this->assertSame( array(), Atria_Connector_Supabase::plans( array() ) );
	}

	public function test_the_sync_activity_sends_the_plans() {
		$this->connect();
		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'price' => $this->price(), 'sync_usage_daily' => array() ) );

		$this->assertCount( 4, $this->rest_data( $this->admin()->get_sync_activity() )['plans'] );
	}

	public function test_the_sync_activity_says_whether_loyalty_is_on() {
		$this->connect();
		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'loyalty_enabled' => true, 'sync_usage_daily' => array() ) );
		$this->assertTrue( $this->rest_data( $this->admin()->get_sync_activity() )['loyalty'] );

		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'sync_usage_daily' => array() ) );
		$this->assertFalse( $this->rest_data( $this->admin()->get_sync_activity() )['loyalty'] );
	}

	private function admin() {
		return new Atria_Connector_Admin();
	}

	private function logs( array $params ) {
		return $this->admin()->get_logs( new WP_REST_Request( $params ) );
	}

	/** Log rows with ids 1..$count. */
	private function rows( $count ) {
		return array_map( fn( $id ) => array( 'id' => $id, 'entity' => 'product', 'status' => 'success' ), range( 1, max( 1, $count ) ) );
	}

	/** The query string the API was asked for, as an array. */
	private function sent_query() {
		parse_str( (string) parse_url( Fake_WP::$requests[0]['url'], PHP_URL_QUERY ), $query );
		return $query;
	}

	/* ---------- /sync-activity ---------- */

	public function test_activity_when_not_connected_sends_nothing() {
		$this->assertSame( array( 'connected' => false ), $this->rest_data( $this->admin()->get_sync_activity() ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_activity_returns_the_usage_and_daily_rows() {
		$this->connect();
		$usage = array( 'products_synced' => 101, 'products_failed' => 0, 'updated_at' => '2026-11-23T07:04:05+00:00' );
		$daily = array( array( 'usage_date' => '2026-11-23', 'products_synced' => 101 ) );
		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'environment' => 'sandbox', 'sync_usage' => $usage, 'sync_usage_daily' => $daily ) );

		$data = $this->rest_data( $this->admin()->get_sync_activity() );

		$this->assertSame( array( 'connected' => true, 'environment' => 'sandbox', 'usage' => $usage, 'daily' => $daily, 'plans' => array(), 'loyalty' => false ), $data );
	}

	public function test_activity_turns_daily_rows_keyed_by_date_into_a_list() {
		$this->connect();
		Fake_WP::respond(
			200,
			array( 'sync_usage_daily' => array( '2026-11-22' => array( 'usage_date' => '2026-11-22' ), '2026-11-23' => array( 'usage_date' => '2026-11-23' ) ) )
		);

		$daily = $this->rest_data( $this->admin()->get_sync_activity() )['daily'];

		$this->assertSame( array( 0, 1 ), array_keys( $daily ) );
	}

	public function test_activity_with_no_usage_yet_is_null_and_empty() {
		$this->connect();
		Fake_WP::respond( 200, array( 'sync_usage' => 'not-an-array' ) );

		$data = $this->rest_data( $this->admin()->get_sync_activity() );

		$this->assertNull( $data['usage'] );
		$this->assertSame( array(), $data['daily'] );
		$this->assertSame( '', $data['environment'] );
	}

	public function test_activity_api_error_is_a_502() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$this->assertRestError( 'atria_connector_usage_failed', 502, $this->admin()->get_sync_activity() );
	}

	/* ---------- /logs ---------- */

	public function test_logs_when_not_connected_are_empty_and_send_nothing() {
		$data = $this->rest_data( $this->logs( array( 'limit' => 20 ) ) );

		$this->assertSame( array( 'connected' => false, 'logs' => array(), 'has_more' => false ), $data );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_logs_ask_for_one_more_row_than_the_page_with_the_offset() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'offset' => 40 ) );

		$this->assertStringStartsWith( 'https://project.supabase.test/functions/v1/logs?', Fake_WP::$requests[0]['url'] );
		$this->assertSame( array( 'limit' => '21', 'offset' => '40' ), $this->sent_query() );
	}

	public function test_a_full_page_plus_one_means_there_is_a_next_page() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => $this->rows( 21 ) ) );

		$data = $this->rest_data( $this->logs( array( 'limit' => 20 ) ) );

		$this->assertCount( 20, $data['logs'], 'The extra row is not shown.' );
		$this->assertSame( 20, end( $data['logs'] )['id'] );
		$this->assertTrue( $data['has_more'] );
	}

	public function test_exactly_a_full_page_means_this_is_the_last_page() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => $this->rows( 20 ) ) );

		$data = $this->rest_data( $this->logs( array( 'limit' => 20 ) ) );

		$this->assertCount( 20, $data['logs'] );
		$this->assertFalse( $data['has_more'] );
	}

	public function test_an_empty_page() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array(), 'usage' => array() ) );

		$data = $this->rest_data( $this->logs( array( 'limit' => 20, 'offset' => 100 ) ) );

		$this->assertSame( array(), $data['logs'] );
		$this->assertFalse( $data['has_more'] );
	}

	#[DataProvider( 'limits' )]
	public function test_the_page_size_is_kept_in_range( $limit, $asked ) {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => $limit ) );

		$this->assertSame( (string) $asked, $this->sent_query()['limit'] );
	}

	public static function limits() {
		return array(
			'missing: 1 row'             => array( null, 2 ),
			'zero: 1 row'                => array( 0, 2 ),
			'the API max (100) in total' => array( 500, 100 ),
			'99 is the largest page'     => array( 99, 100 ),
		);
	}

	public function test_valid_filters_are_passed_on() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'entity' => 'order', 'status' => 'failed' ) );

		$this->assertSame( 'order', $this->sent_query()['entity'] );
		$this->assertSame( 'failed', $this->sent_query()['status'] );
	}

	public function test_unknown_filters_are_dropped_not_sent() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'entity' => 'pricing', 'status' => "success' OR 1=1" ) );

		$this->assertArrayNotHasKey( 'entity', $this->sent_query() );
		$this->assertArrayNotHasKey( 'status', $this->sent_query() );
	}

	public function test_the_action_filter_is_sent_as_the_apis_type() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'action' => 'update' ) );

		$this->assertSame( 'update', $this->sent_query()['type'] );
		$this->assertArrayNotHasKey( 'action', $this->sent_query() );
	}

	public function test_the_points_action_can_be_filtered() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'action' => 'points' ) );

		$this->assertSame( 'points', $this->sent_query()['type'], 'Loyalty points rows.' );
	}

	public function test_an_unknown_action_is_dropped() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'action' => 'delete_everything' ) );

		$this->assertArrayNotHasKey( 'type', $this->sent_query() );
	}

	public function test_reference_and_payload_searches_are_passed_on() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'reference' => ' 1234 ', 'payload' => 'Filled' ) );

		$this->assertSame( '1234', $this->sent_query()['reference'], 'Trimmed.' );
		$this->assertSame( 'Filled', $this->sent_query()['payload'] );
	}

	public function test_spaces_are_sent_as_percent_20_not_plus() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'payload' => 'Not Found', 'reference' => 'A&B' ) );

		$url = Fake_WP::$requests[0]['url'];
		$this->assertStringContainsString( 'payload=Not%20Found', $url );
		$this->assertStringNotContainsString( '+', $url );
		$this->assertStringContainsString( 'reference=A%26B', $url, 'Other special characters are encoded too.' );
	}

	public function test_blank_or_html_searches_are_cleaned() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => array() ) );

		$this->logs( array( 'limit' => 20, 'reference' => '   ', 'payload' => '<script>x</script>Filled' ) );

		$this->assertArrayNotHasKey( 'reference', $this->sent_query() );
		$this->assertSame( 'xFilled', $this->sent_query()['payload'] );
	}

	public function test_a_response_without_logs_is_an_empty_page() {
		$this->connect();
		Fake_WP::respond( 200, array( 'usage' => array() ) );

		$this->assertSame( array(), $this->rest_data( $this->logs( array( 'limit' => 20 ) ) )['logs'] );
	}

	public function test_the_request_and_response_are_logged_with_the_data_collapsed() {
		$this->connect();
		Fake_WP::respond( 200, array( 'logs' => $this->rows( 2 ) ) );

		$this->logs( array( 'limit' => 20, 'reference' => '5740' ) );

		$entry = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'info' === $e['level'] ) )[0];
		$this->assertSame( 'Sync log request returned 2 rows.', $entry['message'] );
		$this->assertSame( 'functions/v1/logs?limit=21&offset=0&reference=5740', $entry['context']['request']['path'] );
		$this->assertSame( array( 'limit' => 21, 'offset' => 0, 'reference' => '5740' ), $entry['context']['request']['query'] );
		$this->assertCount( 2, $entry['context']['response']['logs'] );
	}

	public function test_a_failed_request_logs_the_request_status_and_body() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'operator does not exist: jsonb ~~* unknown' ) );

		$this->logs( array( 'limit' => 20, 'payload' => '5740' ) );

		$entry = array_values( array_filter( Fake_WP::$logs, fn( $e ) => str_starts_with( $e['message'], 'Sync log request failed' ) ) )[0];
		$this->assertSame( 'Sync log request failed: operator does not exist: jsonb ~~* unknown', $entry['message'] );
		$this->assertSame( 'functions/v1/logs?limit=21&offset=0&payload=5740', $entry['context']['request']['path'] );
		$this->assertSame( 500, $entry['context']['response_code'] );
		$this->assertSame( array( 'message' => 'operator does not exist: jsonb ~~* unknown' ), $entry['context']['response'] );
	}

	public function test_logs_api_error_is_a_502() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$result = $this->logs( array( 'limit' => 20 ) );

		$this->assertRestError( 'atria_connector_logs_failed', 502, $result );
		$this->assertSame( 'Down', $result->get_error_message() );
	}
}
