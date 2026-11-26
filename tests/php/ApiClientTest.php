<?php
/**
 * The API client: signed requests, the retry after an expired token, reading responses and errors,
 * and the logger that scrubs secrets.
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\Attributes\DataProvider;

class ApiClientTest extends Test_Case {

	/* ---------- Signed requests ---------- */

	public function test_requests_carry_the_access_token_and_publishable_key() {
		$this->connect( 'access-1' );
		Fake_WP::respond( 200, array( 'ok' => true ) );

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( array( 'ok' => true ), $result );
		$request = Fake_WP::$requests[0];
		$this->assertSame( 'GET', $request['method'] );
		$this->assertSame( 'https://project.supabase.test/functions/v1/account', $request['url'] );
		$this->assertSame( 'Bearer access-1', $request['args']['headers']['Authorization'] );
		$this->assertSame( 'sb_publishable_testkey', $request['args']['headers']['apikey'] );
		$this->assertArrayNotHasKey( 'body', $request['args'], 'A GET sends no body.' );
	}

	#[DataProvider( 'not_connected_calls' )]
	public function test_calls_return_not_connected_without_a_request( callable $call ) {
		$result = $call();

		$this->assertSame( 'atria_connector_not_connected', $result->get_error_code() );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public static function not_connected_calls() {
		return array(
			'get_account'       => array( fn() => Atria_Connector_Supabase::get_account() ),
			'send_order'        => array( fn() => Atria_Connector_Supabase::send_order( 1 ) ),
			'send_loyalty_form' => array( fn() => Atria_Connector_Supabase::send_loyalty_form( array( 'email' => 'a@b.test' ) ) ),
			'bulk_sync'         => array( fn() => Atria_Connector_Supabase::bulk_sync( array() ) ),
			'get_logs'          => array( fn() => Atria_Connector_Supabase::get_logs( array() ) ),
			'lookup_customer'   => array( fn() => Atria_Connector_Supabase::lookup_customer( 'a@b.test' ) ),
		);
	}

	public function test_send_order_posts_the_order_id_with_the_long_timeout() {
		$this->connect();
		Fake_WP::respond( 200, array( 'customer_id' => 'C1' ) );

		Atria_Connector_Supabase::send_order( '42' );

		$this->assertSame( 'https://project.supabase.test/functions/v1/transaction', Fake_WP::$requests[0]['url'] );
		$this->assertSame( array( 'order_id' => 42 ), Fake_WP::request_body( 0 ) );
		$this->assertSame( 90, Fake_WP::$requests[0]['args']['timeout'] );
	}

	/* ---------- Expired token: refresh and retry once ---------- */

	public function test_a_401_refreshes_the_token_and_retries_with_the_new_one() {
		$this->connect( 'access-old', 'refresh-old' );
		Fake_WP::respond( 401, array( 'msg' => 'JWT expired' ) );
		Fake_WP::respond( 200, array( 'access_token' => 'access-new', 'refresh_token' => 'refresh-new' ) );
		Fake_WP::respond( 200, array( 'ok' => true ) );

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( array( 'ok' => true ), $result );
		$this->assertCount( 3, Fake_WP::$requests );
		$this->assertSame( 'Bearer access-old', Fake_WP::$requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( 'Bearer access-new', Fake_WP::$requests[2]['args']['headers']['Authorization'] );
	}

	public function test_a_401_with_a_failed_refresh_returns_the_401_without_retrying() {
		$this->connect();
		Fake_WP::respond( 401, array( 'msg' => 'JWT expired' ) );
		Fake_WP::respond( 400, array( 'msg' => 'Invalid Refresh Token' ) );

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( 'JWT expired', $result->get_error_message() );
		$this->assertSame( 401, $result->get_error_data()['response_code'] );
		$this->assertCount( 2, Fake_WP::$requests );
	}

	public function test_a_second_401_after_the_refresh_is_returned_and_not_retried_again() {
		$this->connect();
		Fake_WP::respond( 401, array( 'msg' => 'JWT expired' ) );
		Fake_WP::respond( 200, array( 'access_token' => 'access-new', 'refresh_token' => 'refresh-new' ) );
		Fake_WP::respond( 401, array( 'msg' => 'Still unauthorised' ) );

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( 'Still unauthorised', $result->get_error_message() );
		$this->assertCount( 3, Fake_WP::$requests );
	}

	public function test_the_customer_lookup_body_is_rebuilt_with_the_new_token_on_retry() {
		$this->connect( 'access-old' );
		Fake_WP::respond( 401 );
		Fake_WP::respond( 200, array( 'access_token' => 'access-new', 'refresh_token' => 'refresh-new' ) );
		Fake_WP::respond( 200, array( 'id' => 'C1' ) );

		Atria_Connector_Supabase::lookup_customer( 'member@example.test' );

		$this->assertSame( 'access-old', Fake_WP::request_body( 0 )['token'] );
		$this->assertSame( 'access-new', Fake_WP::request_body( 2 )['token'] );
		$this->assertSame( 'member@example.test', Fake_WP::request_body( 2 )['email'] );
	}

	/* ---------- Reading responses ---------- */

	public function test_any_2xx_is_a_success() {
		$this->connect();
		Fake_WP::respond( 201, array( 'created' => true ) );

		$this->assertSame( array( 'created' => true ), Atria_Connector_Supabase::get_account() );
	}

	public function test_a_success_with_a_non_json_body_returns_an_empty_array() {
		$this->connect();
		Fake_WP::respond( 200, 'OK' );

		$this->assertSame( array(), Atria_Connector_Supabase::get_account() );
	}

	public function test_an_error_keeps_the_status_code_and_body() {
		$this->connect();
		Fake_WP::respond( 422, array( 'error_code' => 'validation_failed', 'message' => 'Bad mode', 'detail' => 'x' ) );

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( 'validation_failed', $result->get_error_code() );
		$this->assertSame( 'Bad mode', $result->get_error_message() );
		$this->assertSame( 422, $result->get_error_data()['response_code'] );
		$this->assertSame( 'x', $result->get_error_data()['body']['detail'] );
	}

	public function test_an_error_without_an_error_code_gets_the_plugin_code() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Boom' ) );

		$this->assertSame( 'atria_connector_supabase_error', Atria_Connector_Supabase::get_account()->get_error_code() );
	}

	#[DataProvider( 'error_bodies' )]
	public function test_the_error_message_is_read_from_the_body( $body, $expected ) {
		$this->connect();
		Fake_WP::respond( 502, $body );

		$this->assertSame( $expected, Atria_Connector_Supabase::get_account()->get_error_message() );
	}

	public static function error_bodies() {
		return array(
			'msg comes first'             => array( array( 'msg' => 'From msg', 'error' => 'From error', 'message' => 'From message' ), 'From msg' ),
			'then error'                  => array( array( 'error' => 'From error', 'message' => 'From message' ), 'From error' ),
			'then message'                => array( array( 'message' => 'From message' ), 'From message' ),
			'a non-string error skipped'  => array( array( 'error' => array( 'nested' => 1 ), 'message' => 'From message' ), 'From message' ),
			'nothing usable: HTTP status' => array( array( 'foo' => 'bar' ), 'Supabase request failed (HTTP 502).' ),
			'an HTML error page'          => array( '<html>Bad gateway</html>', 'Supabase request failed (HTTP 502).' ),
		);
	}

	public function test_an_error_is_logged_with_the_path_but_not_the_query_string() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Boom' ) );

		Atria_Connector_Supabase::get_logs( array( 'limit' => 21 ) );

		$this->assertSame( 'Supabase GET functions/v1/logs returned 500: Boom', Fake_WP::logged( 'error' )[0] );
	}

	public function test_a_timeout_is_returned_as_the_transport_error() {
		$this->connect();
		Fake_WP::fail_transport();

		$result = Atria_Connector_Supabase::get_account();

		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertCount( 1, Fake_WP::$requests, 'A transport error is not a 401, so there is no retry.' );
	}

	/* ---------- Logger ---------- */

	public function test_logs_go_to_the_atria_connector_source() {
		Atria_Connector_Logger::info( 'Hello' );

		$this->assertSame( 'atria-connector', Fake_WP::$logs[0]['source'] );
		$this->assertSame( 'info', Fake_WP::$logs[0]['level'] );
	}

	#[DataProvider( 'secrets' )]
	public function test_the_logger_scrubs_secrets( $message, $expected ) {
		Atria_Connector_Logger::error( $message );

		$this->assertSame( $expected, Fake_WP::logged( 'error' )[0] );
	}

	public static function secrets() {
		return array(
			'access token'      => array( 'Bearer eyJhbGciOi.eyJzdWIiOi.SflKxwRJ done', 'Bearer [token] done' ),
			'publishable key'   => array( 'key sb_publishable_abc123', 'key [key]' ),
			'secret key'        => array( 'key sb_secret_abc123', 'key [key]' ),
			'woo consumer key'  => array( 'ck_1a2b3c and cs_4d5e6f', '[key] and [key]' ),
			'webhook url token' => array( 'https://x.test/functions/v1/hook/AbC123?x=1', 'https://x.test/functions/v1/hook/[token]?x=1' ),
			'plain text kept'   => array( 'Order #12 synced', 'Order #12 synced' ),
		);
	}

	public function test_data_goes_in_the_context_so_the_message_stays_one_line() {
		Atria_Connector_Logger::info( 'Bulk sync finished.', array( 'response' => array( 'fetched' => 20, 'name' => 'Café' ) ) );

		$this->assertSame( 'Bulk sync finished.', Fake_WP::$logs[0]['message'] );
		$this->assertSame( array( 'response' => array( 'fetched' => 20, 'name' => 'Café' ) ), Fake_WP::$logs[0]['context'] );
		$this->assertSame( 'atria-connector', Fake_WP::$logs[0]['source'], 'The source is kept alongside the context.' );
	}

	public function test_no_context_is_just_the_source() {
		Atria_Connector_Logger::warning( 'Hello' );

		$this->assertSame( array(), Fake_WP::$logs[0]['context'] );
	}

	public function test_secrets_in_the_context_are_scrubbed_at_any_depth() {
		Atria_Connector_Logger::error(
			'Failed.',
			array(
				'response' => array(
					'token'  => 'eyJhbGciOi.eyJzdWIiOi.SflKxwRJ',
					'nested' => array( 'key' => 'ck_1a2b3c', 'count' => 3, 'ok' => true ),
				),
			)
		);

		$this->assertSame(
			array( 'response' => array( 'token' => '[token]', 'nested' => array( 'key' => '[key]', 'count' => 3, 'ok' => true ) ) ),
			Fake_WP::$logs[0]['context']
		);
	}
}
