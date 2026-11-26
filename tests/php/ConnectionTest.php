<?php
/**
 * Connection: signing in, the stored tokens, the token refresh and the /connection REST route.
 *
 * @package Atria_Connector
 */

class ConnectionTest extends Test_Case {

	private function admin() {
		return new Atria_Connector_Admin();
	}

	private function sign_in_ok() {
		Fake_WP::respond( 200, array( 'access_token' => 'access-new', 'refresh_token' => 'refresh-new' ) );
	}

	/* ---------- is_connected ---------- */

	public function test_not_connected_with_no_tokens() {
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
	}

	public function test_not_connected_with_only_a_refresh_token() {
		Fake_WP::$options[ Atria_Connector_Supabase::REFRESH_TOKEN_OPTION ] = 'refresh-1';
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
	}

	public function test_not_connected_with_only_an_access_token() {
		Fake_WP::$options[ Atria_Connector_Supabase::ACCESS_TOKEN_OPTION ] = 'access-1';
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
	}

	public function test_not_connected_with_empty_token_strings() {
		$this->connect( '', '' );
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
	}

	public function test_connected_with_both_tokens() {
		$this->connect();
		$this->assertTrue( Atria_Connector_Supabase::is_connected() );
	}

	/* ---------- sign_in ---------- */

	public function test_sign_in_stores_tokens_email_schedules_refresh_and_fetches_settings() {
		$this->sign_in_ok();
		Fake_WP::respond( 200, array( 'store_name' => 'Test store' ) );

		$result = Atria_Connector_Supabase::sign_in( 'store@example.test', 'secret-password' );

		$this->assertTrue( $result );
		$this->assertSame( 'access-new', get_option( Atria_Connector_Supabase::ACCESS_TOKEN_OPTION ) );
		$this->assertSame( 'refresh-new', get_option( Atria_Connector_Supabase::REFRESH_TOKEN_OPTION ) );
		$this->assertSame( 'store@example.test', get_option( Atria_Connector_Supabase::EMAIL_OPTION ) );
		$this->assertSame( array( 'store_name' => 'Test store' ), get_option( Atria_Connector_Supabase::SETTINGS_OPTION ) );

		// The old schedule is removed before the new one is added, every 55 minutes.
		$this->assertSame( array( 'unschedule', 'recurring' ), array_column( Fake_WP::$scheduled, 'fn' ) );
		$this->assertSame( 55 * 60, Fake_WP::$scheduled[1]['interval'] );
	}

	public function test_sign_in_sends_the_password_grant_with_the_publishable_key() {
		$this->sign_in_ok();
		Fake_WP::respond( 200, array() );

		Atria_Connector_Supabase::sign_in( 'store@example.test', 'secret-password' );

		$request = Fake_WP::$requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'https://project.supabase.test/auth/v1/token?grant_type=password', $request['url'] );
		$this->assertSame( 'sb_publishable_testkey', $request['args']['headers']['apikey'] );
		$this->assertSame(
			array( 'email' => 'store@example.test', 'password' => 'secret-password' ),
			Fake_WP::request_body( 0 )
		);
	}

	public function test_sign_in_uses_the_saved_project_url_without_a_double_slash() {
		Fake_WP::$options[ Atria_Connector_Supabase::URL_OPTION ] = 'https://other.supabase.test/';
		$this->sign_in_ok();
		Fake_WP::respond( 200, array() );

		Atria_Connector_Supabase::sign_in( 'store@example.test', 'pw' );

		$this->assertSame( 'https://other.supabase.test/auth/v1/token?grant_type=password', Fake_WP::$requests[0]['url'] );
	}

	public function test_sign_in_with_wrong_credentials_returns_the_api_error_and_stores_nothing() {
		Fake_WP::respond( 400, array( 'code' => 400, 'error_code' => 'invalid_credentials', 'msg' => 'Invalid login credentials' ) );

		$result = Atria_Connector_Supabase::sign_in( 'store@example.test', 'wrong' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_credentials', $result->get_error_code() );
		$this->assertSame( 'Invalid login credentials', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['response_code'] );
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
		$this->assertFalse( get_option( Atria_Connector_Supabase::EMAIL_OPTION ) );
		$this->assertSame( array(), Fake_WP::$scheduled );
	}

	public function test_sign_in_with_a_200_but_no_tokens_is_an_error() {
		Fake_WP::respond( 200, array( 'access_token' => 'only-access' ) );

		$result = Atria_Connector_Supabase::sign_in( 'store@example.test', 'pw' );

		$this->assertSame( 'atria_connector_no_token', $result->get_error_code() );
		$this->assertFalse( Atria_Connector_Supabase::is_connected() );
	}

	public function test_sign_in_when_the_api_cannot_be_reached_is_an_error_and_logged() {
		Fake_WP::fail_transport();

		$result = Atria_Connector_Supabase::sign_in( 'store@example.test', 'pw' );

		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'Supabase POST auth/v1/token failed', Fake_WP::logged( 'error' )[0] );
	}

	public function test_sign_in_still_connects_when_the_settings_fetch_fails() {
		$this->sign_in_ok();
		Fake_WP::respond( 500, array( 'message' => 'Account function crashed' ) );

		$result = Atria_Connector_Supabase::sign_in( 'store@example.test', 'pw' );

		$this->assertTrue( $result );
		$this->assertTrue( Atria_Connector_Supabase::is_connected() );
		$this->assertFalse( get_option( Atria_Connector_Supabase::SETTINGS_OPTION ) );
		$this->assertStringContainsString( 'Account settings refresh failed', implode( "\n", Fake_WP::logged( 'error' ) ) );
	}

	public function test_sign_in_never_writes_the_password_or_tokens_to_the_log() {
		Fake_WP::respond( 400, array( 'msg' => 'Invalid login credentials' ) );
		Atria_Connector_Supabase::sign_in( 'store@example.test', 'secret-password' );

		$this->assertStringNotContainsString( 'secret-password', implode( "\n", Fake_WP::logged() ) );
	}

	/* ---------- refresh_session ---------- */

	public function test_refresh_without_a_refresh_token_unschedules_and_returns_an_error() {
		$result = Atria_Connector_Supabase::refresh_session();

		$this->assertSame( 'atria_connector_not_connected', $result->get_error_code() );
		$this->assertSame( array( 'unschedule' ), array_column( Fake_WP::$scheduled, 'fn' ) );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_refresh_replaces_both_tokens() {
		$this->connect( 'access-old', 'refresh-old' );
		$this->sign_in_ok();

		$this->assertTrue( Atria_Connector_Supabase::refresh_session() );

		$this->assertSame( 'https://project.supabase.test/auth/v1/token?grant_type=refresh_token', Fake_WP::$requests[0]['url'] );
		$this->assertSame( array( 'refresh_token' => 'refresh-old' ), Fake_WP::request_body( 0 ) );
		$this->assertSame( 'access-new', get_option( Atria_Connector_Supabase::ACCESS_TOKEN_OPTION ) );
		$this->assertSame( 'refresh-new', get_option( Atria_Connector_Supabase::REFRESH_TOKEN_OPTION ) );
	}

	public function test_a_failed_refresh_keeps_the_old_tokens_and_logs_it() {
		$this->connect( 'access-old', 'refresh-old' );
		Fake_WP::respond( 400, array( 'msg' => 'Invalid Refresh Token: Already Used' ) );

		$result = Atria_Connector_Supabase::refresh_session();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'access-old', get_option( Atria_Connector_Supabase::ACCESS_TOKEN_OPTION ) );
		$this->assertStringContainsString( 'Token refresh failed: Invalid Refresh Token', implode( "\n", Fake_WP::logged( 'error' ) ) );
	}

	/* ---------- REST: /connection ---------- */

	public function test_get_connection_when_not_connected() {
		$data = $this->rest_data( $this->admin()->get_connection() );

		$this->assertSame( array( 'connected' => false, 'email' => '', 'environment' => '' ), $data );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_get_connection_when_connected_shows_the_email_and_environment() {
		$this->connect();
		$this->settings( array( 'environment' => 'sandbox' ) );
		Fake_WP::$options[ Atria_Connector_Supabase::EMAIL_OPTION ] = 'store@example.test';

		$data = $this->rest_data( $this->admin()->get_connection() );

		$this->assertSame( array( 'connected' => true, 'email' => 'store@example.test', 'environment' => 'sandbox' ), $data );
		$this->assertSame( array(), Fake_WP::$requests, 'The environment comes from the stored settings.' );
	}

	public function test_get_connection_fetches_the_settings_when_none_are_stored() {
		$this->connect();
		Fake_WP::respond( 200, array( 'environment' => 'production' ) );

		$this->assertSame( 'production', $this->rest_data( $this->admin()->get_connection() )['environment'] );
	}

	public function test_get_connection_still_works_when_the_settings_cannot_be_fetched() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$data = $this->rest_data( $this->admin()->get_connection() );

		$this->assertTrue( $data['connected'] );
		$this->assertSame( '', $data['environment'] );
	}

	/* ---------- environment ---------- */

	#[PHPUnit\Framework\Attributes\DataProvider( 'environments' )]
	public function test_the_environment_is_read_from_the_settings( $settings, $expected ) {
		$this->assertSame( $expected, Atria_Connector_Supabase::environment( $settings ) );
	}

	public static function environments() {
		return array(
			'sandbox'                  => array( array( 'environment' => 'sandbox' ), 'sandbox' ),
			'production'               => array( array( 'environment' => 'production' ), 'production' ),
			'any case and spaces'      => array( array( 'environment' => ' Production ' ), 'production' ),
			'an unknown value'         => array( array( 'environment' => 'staging' ), '' ),
			'not a string'             => array( array( 'environment' => array( 'sandbox' ) ), '' ),
			'missing'                  => array( array( 'store_name' => 'x' ), '' ),
			'no settings'              => array( array(), '' ),
			'settings are not an array' => array( 'broken', '' ),
		);
	}

	public function test_connect_without_an_email_is_a_400_and_sends_nothing() {
		$result = $this->admin()->connect( new WP_REST_Request( array( 'password' => 'pw' ) ) );

		$this->assertRestError( 'atria_connector_missing_credentials', 400, $result );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_connect_without_a_password_is_a_400() {
		$result = $this->admin()->connect( new WP_REST_Request( array( 'email' => 'store@example.test' ) ) );

		$this->assertRestError( 'atria_connector_missing_credentials', 400, $result );
	}

	public function test_connect_with_an_invalid_email_is_a_400() {
		$result = $this->admin()->connect( new WP_REST_Request( array( 'email' => 'not-an-email', 'password' => 'pw' ) ) );

		$this->assertRestError( 'atria_connector_missing_credentials', 400, $result );
	}

	public function test_connect_with_wrong_credentials_is_a_400_with_the_api_message() {
		Fake_WP::respond( 400, array( 'error_code' => 'invalid_credentials', 'msg' => 'Invalid login credentials' ) );

		$result = $this->admin()->connect( new WP_REST_Request( array( 'email' => 'store@example.test', 'password' => 'wrong' ) ) );

		$this->assertRestError( 'invalid_credentials', 400, $result );
		$this->assertSame( 'Invalid login credentials', $result->get_error_message() );
	}

	public function test_connect_success_returns_connected_the_email_and_environment() {
		$this->sign_in_ok();
		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'environment' => 'sandbox' ) );

		$data = $this->rest_data(
			$this->admin()->connect( new WP_REST_Request( array( 'email' => ' store@example.test ', 'password' => 'pw' ) ) )
		);

		$this->assertSame( array( 'connected' => true, 'email' => 'store@example.test', 'environment' => 'sandbox' ), $data );
		$this->assertCount( 2, Fake_WP::$requests, 'Sign in, then one settings fetch.' );
	}
}
