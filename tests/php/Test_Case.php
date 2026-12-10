<?php
/**
 * Base test case: every test starts with an empty fake site.
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\TestCase;

abstract class Test_Case extends TestCase {

	/** @var Memory_Sync_Queue_Store The sync queue for this test. */
	protected $queue;

	/** @var Memory_Loyalty_Log_Store The loyalty log for this test. */
	protected $loyalty_log;

	protected function setUp(): void {
		parent::setUp();
		Fake_WP::reset();
		$this->queue = new Memory_Sync_Queue_Store();
		self::set_private( Atria_Connector_Sync_Queue::class, 'store', $this->queue );
		self::set_private( Atria_Connector_Sync_Queue::class, 'handlers', array() );
		$this->loyalty_log = new Memory_Loyalty_Log_Store();
		self::set_private( Atria_Connector_Loyalty_Log::class, 'store', $this->loyalty_log );
		Atria_Connector_Loyalty_Members::$looked_up = array();
		Atria_Connector_Loyalty_Members::$fresh     = array();
	}

	/**
	 * Set a private static property, so the plugin needs no code only for tests
	 * (e.g. rows kept in memory instead of the database table).
	 */
	private static function set_private( $class, $property, $value ) {
		( new ReflectionProperty( $class, $property ) )->setValue( null, $value );
	}

	/** The one sync queue row, failing if there isn't exactly one. */
	protected function only_queue_row() {
		$this->assertCount( 1, $this->queue->rows, 'Expected one sync queue row.' );
		return array_values( $this->queue->rows )[0];
	}

	protected function tearDown(): void {
		// A test that queued more responses than the code used has a wrong idea of the flow.
		$this->assertSame( array(), Fake_WP::$responses, 'Not every queued HTTP response was used.' );
		parent::tearDown();
	}

	/** Store both tokens, as a signed in site has. */
	protected function connect( $access = 'access-1', $refresh = 'refresh-1' ) {
		Fake_WP::$options[ Atria_Connector_Supabase::ACCESS_TOKEN_OPTION ]  = $access;
		Fake_WP::$options[ Atria_Connector_Supabase::REFRESH_TOKEN_OPTION ] = $refresh;
	}

	/** Store account settings, as a fetch from the API would. */
	protected function settings( array $settings ) {
		Fake_WP::$options[ Atria_Connector_Supabase::SETTINGS_OPTION ] = $settings;
	}

	/** The data of a REST response, or the error data of a WP_Error. */
	protected function rest_data( $response ) {
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data()['data'];
	}

	/** Assert a WP_Error with this code and HTTP status. */
	protected function assertRestError( $code, $status, $result ) {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] ?? null );
	}
}
