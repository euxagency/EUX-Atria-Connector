<?php
/**
 * Bulk product sync: the /bulk-sync REST route's checks, what is sent to the API, and the logs.
 *
 * @package Atria_Connector
 */

class BulkSyncTest extends Test_Case {

	private function bulk_sync( array $params ) {
		return ( new Atria_Connector_Admin() )->bulk_sync( new WP_REST_Request( $params ) );
	}

	private function valid( array $overrides = array() ) {
		return array_merge(
			array(
				'mode'       => 'create_update',
				'batch_size' => 20,
				'skip'       => 0,
				'fields'     => array( 'name', 'regular_price' ),
			),
			$overrides
		);
	}

	private function api_result( array $overrides = array() ) {
		return array_merge(
			array( 'fetched' => 3, 'created' => 1, 'updated' => 2, 'skipped' => 0, 'failed' => 0, 'errors' => array() ),
			$overrides
		);
	}

	/* ---------- Checks before anything is sent ---------- */

	public function test_not_connected_is_a_400() {
		$this->assertRestError( 'atria_connector_not_connected', 400, $this->bulk_sync( $this->valid() ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_a_missing_mode_is_a_400() {
		$this->connect();
		$params = $this->valid();
		unset( $params['mode'] );

		$this->assertRestError( 'atria_connector_bulk_sync_mode', 400, $this->bulk_sync( $params ) );
	}

	public function test_an_unknown_mode_is_a_400() {
		$this->connect();

		$this->assertRestError( 'atria_connector_bulk_sync_mode', 400, $this->bulk_sync( $this->valid( array( 'mode' => 'delete' ) ) ) );
	}

	public function test_no_fields_is_a_400() {
		$this->connect();

		$this->assertRestError( 'atria_connector_bulk_sync_fields', 400, $this->bulk_sync( $this->valid( array( 'fields' => array() ) ) ) );
	}

	public function test_only_unknown_fields_is_a_400() {
		$this->connect();

		$this->assertRestError( 'atria_connector_bulk_sync_fields', 400, $this->bulk_sync( $this->valid( array( 'fields' => array( 'password', 'delete_media' ) ) ) ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	/* ---------- What is sent ---------- */

	public function test_the_request_is_posted_to_the_products_function_with_the_long_timeout() {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );

		$this->bulk_sync( $this->valid() );

		$this->assertSame( 'POST', Fake_WP::$requests[0]['method'] );
		$this->assertSame( 'https://project.supabase.test/functions/v1/products', Fake_WP::$requests[0]['url'] );
		$this->assertSame( 90, Fake_WP::$requests[0]['args']['timeout'] );
		$this->assertSame(
			array( 'mode' => 'create_update', 'batch_size' => 20, 'skip' => 0, 'is_ecommerce' => true, 'manage_stock' => false, 'fields' => array( 'name', 'regular_price' ) ),
			Fake_WP::request_body( 0 )
		);
	}

	#[PHPUnit\Framework\Attributes\DataProvider( 'ecommerce_values' )]
	public function test_the_send_to_ecommerce_filter( $value, $expected ) {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );
		$params = $this->valid( array( 'is_ecommerce' => $value ) );
		if ( 'missing' === $value ) {
			unset( $params['is_ecommerce'] );
		}

		$this->bulk_sync( $params );

		$this->assertSame( $expected, Fake_WP::request_body( 0 )['is_ecommerce'] );
	}

	public static function ecommerce_values() {
		return array(
			'on'                 => array( true, true ),
			'off'                => array( false, false ),
			'missing: on'        => array( 'missing', true ),
			'"false" text: off'  => array( 'false', false ),
			'"0" text: off'      => array( '0', false ),
			'"true" text: on'    => array( 'true', true ),
		);
	}

	#[PHPUnit\Framework\Attributes\DataProvider( 'manage_stock_values' )]
	public function test_the_allow_managing_stock_setting( $value, $expected ) {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );
		$params = 'missing' === $value ? $this->valid() : $this->valid( array( 'manage_stock' => $value ) );

		$this->bulk_sync( $params );

		$this->assertSame( $expected, Fake_WP::request_body( 0 )['manage_stock'] );
	}

	public static function manage_stock_values() {
		return array(
			'on'                => array( true, true ),
			'off'               => array( false, false ),
			'missing: off'      => array( 'missing', false ),
			'"false" text: off' => array( 'false', false ),
			'"true" text: on'   => array( 'true', true ),
		);
	}

	public function test_stock_quantity_is_only_sent_while_managing_stock_is_allowed() {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );
		Fake_WP::respond( 200, $this->api_result() );

		$this->bulk_sync( $this->valid( array( 'manage_stock' => false, 'fields' => array( 'name', 'stock_quantity' ) ) ) );
		$this->bulk_sync( $this->valid( array( 'manage_stock' => true, 'fields' => array( 'name', 'stock_quantity' ) ) ) );

		$this->assertSame( array( 'name' ), Fake_WP::request_body( 0 )['fields'] );
		$this->assertSame( array( 'name', 'stock_quantity' ), Fake_WP::request_body( 1 )['fields'] );
	}

	public function test_unknown_and_repeated_fields_are_dropped_and_put_in_the_api_order() {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );

		$this->bulk_sync( $this->valid( array( 'fields' => array( '_uom', 'hacker', 'name', 'name', 'image' ) ) ) );

		$this->assertSame( array( 'name', 'image', '_uom' ), Fake_WP::request_body( 0 )['fields'] );
	}

	/**
	 * Batch size is kept between 1 and 50; skip is never negative.
	 */
	#[PHPUnit\Framework\Attributes\DataProvider( 'batch_sizes' )]
	public function test_the_batch_size_and_skip_are_kept_in_range( $batch_size, $skip, $sent_batch, $sent_skip ) {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );

		$this->bulk_sync( $this->valid( array( 'batch_size' => $batch_size, 'skip' => $skip ) ) );

		$this->assertSame( $sent_batch, Fake_WP::request_body( 0 )['batch_size'] );
		$this->assertSame( $sent_skip, Fake_WP::request_body( 0 )['skip'] );
	}

	public static function batch_sizes() {
		return array(
			'the default 20'    => array( 20, 0, 20, 0 ),
			'zero becomes 1'    => array( 0, 0, 1, 0 ),
			'missing becomes 1' => array( null, null, 1, 0 ),
			'above the max: 50' => array( 500, 40, 50, 40 ),
			'text becomes 1'    => array( 'abc', 'abc', 1, 0 ),
		);
	}

	/* ---------- Results ---------- */

	public function test_a_successful_sync_returns_the_api_result() {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );

		$this->assertSame( $this->api_result(), $this->rest_data( $this->bulk_sync( $this->valid() ) ) );
	}

	public function test_a_successful_sync_logs_the_start_and_the_finish() {
		$this->connect();
		Fake_WP::respond( 200, $this->api_result() );

		$this->bulk_sync( $this->valid() );

		$info = Fake_WP::logged( 'info' );
		$this->assertSame( 'Bulk sync (mode create_update, batch size 20, skip 0, e-commerce only yes, manage stock no, fields name, regular_price) started.', $info[0] );
		$this->assertMatchesRegularExpression( '/^Bulk sync \(mode create_update, batch size 20, skip 0, e-commerce only yes, manage stock no, fields name, regular_price\) finished in [0-9.]+s: 3 fetched, 1 created, 2 updated, 0 skipped, 0 failed\.$/', $info[1] );
		$start = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'info' === $e['level'] ) )[0];
		$this->assertSame( 'create_update', $start['context']['request']['body']['mode'], 'What was sent is logged when it starts.' );
		$finish = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'info' === $e['level'] ) )[1];
		$this->assertSame( $this->api_result(), $finish['context']['response'], 'The full response is in the context, collapsed in the log viewer.' );
		$this->assertSame( 'POST', $finish['context']['request']['method'] );
		$this->assertSame( array( 'name', 'regular_price' ), $finish['context']['request']['body']['fields'] );
		$this->assertSame( array(), Fake_WP::logged( 'warning' ) );
	}

	public function test_a_200_with_failed_items_is_still_a_success_but_logged_as_a_warning() {
		$this->connect();
		$result = $this->api_result( array( 'failed' => 2, 'errors' => array( array( 'sku' => 'A1', 'message' => 'Bad price' ) ) ) );
		Fake_WP::respond( 200, $result );

		$this->assertSame( $result, $this->rest_data( $this->bulk_sync( $this->valid() ) ) );
		$this->assertStringEndsWith( '2 failed.', Fake_WP::logged( 'warning' )[0] );
		$warning = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'warning' === $e['level'] ) )[0];
		$this->assertSame( 'A1', $warning['context']['response']['errors'][0]['sku'] );
	}

	public function test_an_api_error_is_a_502_with_its_message_and_the_body_is_logged() {
		$this->connect();
		Fake_WP::respond( 400, array( 'error' => 'Product sync is turned off for this store' ) );

		$result = $this->bulk_sync( $this->valid() );

		$this->assertRestError( 'atria_connector_bulk_sync_failed', 502, $result );
		$this->assertSame( 'Product sync is turned off for this store', $result->get_error_message() );
		$bulk_error = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'error' === $e['level'] && str_starts_with( $e['message'], 'Bulk sync' ) ) )[0];
		$this->assertMatchesRegularExpression( '/failed after [0-9.]+s: Product sync is turned off for this store$/', $bulk_error['message'] );
		$this->assertSame( 400, $bulk_error['context']['response_code'] );
		$this->assertSame( array( 'error' => 'Product sync is turned off for this store' ), $bulk_error['context']['response'] );
		$this->assertArrayHasKey( 'request', $bulk_error['context'] );
	}

	public function test_a_response_without_the_counts_is_logged_as_a_warning() {
		$this->connect();
		Fake_WP::respond( 200, array( 'data' => $this->api_result() ) ); // e.g. Supabase now wraps the counts.

		$this->bulk_sync( $this->valid() );

		$warning = array_values( array_filter( Fake_WP::$logs, fn( $e ) => 'warning' === $e['level'] ) )[0];
		$this->assertStringEndsWith( 'the response has no fetched, created, updated, skipped, failed, so those show as 0. Check the response below.', $warning['message'] );
		$this->assertSame( array( 'data' => $this->api_result() ), $warning['context']['response'] );
	}

	public function test_a_timeout_is_a_502() {
		$this->connect();
		Fake_WP::fail_transport( 'cURL error 28: Operation timed out after 90001 milliseconds' );

		$result = $this->bulk_sync( $this->valid() );

		$this->assertRestError( 'atria_connector_bulk_sync_failed', 502, $result );
		$this->assertStringContainsString( 'timed out', $result->get_error_message() );
	}
}
