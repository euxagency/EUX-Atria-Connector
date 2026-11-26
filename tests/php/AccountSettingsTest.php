<?php
/**
 * Account settings: what is kept from the API, when they are fetched, and the wait after a failed fetch.
 *
 * @package Atria_Connector
 */

class AccountSettingsTest extends Test_Case {

	public function test_refresh_keeps_the_settings_but_not_the_id_or_secrets() {
		$this->connect();
		Fake_WP::respond(
			200,
			array(
				'id'                     => 'acc-123',
				'woo_consumer_key'       => 'ck_secret',
				'webhook_url'            => 'https://x.test/functions/v1/hook/abc',
				'email'                  => 'store@example.test',
				'loyalty_enabled'        => true,
				'allowed_order_statuses' => array( 'processing' ),
			)
		);

		$settings = Atria_Connector_Supabase::refresh_account_settings();

		$expected = array(
			'email'                  => 'store@example.test',
			'loyalty_enabled'        => true,
			'allowed_order_statuses' => array( 'processing' ),
		);
		$this->assertSame( $expected, $settings );
		$this->assertSame( $expected, get_option( Atria_Connector_Supabase::SETTINGS_OPTION ) );
	}

	public function test_a_successful_refresh_clears_the_retry_wait() {
		$this->connect();
		Fake_WP::$transients[ Atria_Connector_Supabase::SETTINGS_RETRY_WAIT ] = 1;
		Fake_WP::respond( 200, array( 'loyalty_enabled' => false ) );

		Atria_Connector_Supabase::refresh_account_settings();

		$this->assertFalse( get_transient( Atria_Connector_Supabase::SETTINGS_RETRY_WAIT ) );
	}

	public function test_a_failed_refresh_keeps_the_last_settings() {
		$this->connect();
		$this->settings( array( 'loyalty_enabled' => true ) );
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$result = Atria_Connector_Supabase::refresh_account_settings();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'loyalty_enabled' => true ), get_option( Atria_Connector_Supabase::SETTINGS_OPTION ) );
	}

	public function test_stored_settings_are_returned_without_a_request() {
		$this->connect();
		$this->settings( array( 'loyalty_enabled' => true ) );

		$this->assertSame( array( 'loyalty_enabled' => true ), Atria_Connector_Supabase::get_account_settings() );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_no_settings_and_not_connected_returns_empty_without_a_request() {
		$this->assertSame( array(), Atria_Connector_Supabase::get_account_settings() );
		$this->assertSame( array(), Fake_WP::$requests );
	}

	public function test_no_settings_while_connected_fetches_and_stores_them() {
		$this->connect();
		Fake_WP::respond( 200, array( 'id' => 'acc-1', 'earn_amount' => 10 ) );

		$this->assertSame( array( 'earn_amount' => 10 ), Atria_Connector_Supabase::get_account_settings() );
		$this->assertSame( array( 'earn_amount' => 10 ), get_option( Atria_Connector_Supabase::SETTINGS_OPTION ) );
	}

	public function test_a_stored_value_that_is_not_an_array_is_fetched_again() {
		$this->connect();
		Fake_WP::$options[ Atria_Connector_Supabase::SETTINGS_OPTION ] = 'broken';
		Fake_WP::respond( 200, array( 'earn_amount' => 10 ) );

		$this->assertSame( array( 'earn_amount' => 10 ), Atria_Connector_Supabase::get_account_settings() );
	}

	public function test_a_failed_fetch_waits_before_trying_again() {
		$this->connect();
		Fake_WP::respond( 500, array( 'message' => 'Down' ) );

		$this->assertSame( array(), Atria_Connector_Supabase::get_account_settings() );
		$this->assertSame( 1, get_transient( Atria_Connector_Supabase::SETTINGS_RETRY_WAIT ) );

		// While the wait is set, no more requests are sent (the order sync calls this on every order).
		$this->assertSame( array(), Atria_Connector_Supabase::get_account_settings() );
		$this->assertCount( 1, Fake_WP::$requests );
	}
}
