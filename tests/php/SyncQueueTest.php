<?php
/**
 * Sync queue: keeping failed sends, the retry schedule, which errors retry by themselves,
 * running a row, the sweep, and the order and loyalty sign-up hand-offs.
 *
 * @package Atria_Connector
 */

use PHPUnit\Framework\Attributes\DataProvider;

class SyncQueueTest extends Test_Case {

	private function order_item( $id = 100, $status = 'processing' ) {
		return array(
			'type'      => Atria_Connector_Sync_Queue::TYPE_ORDER,
			'key'       => Atria_Connector_Sync_Queue::order_key( $id ),
			'object_id' => $id,
			'reference' => (string) $id,
			'payload'   => array( 'status' => $status ),
		);
	}

	private function http_error( $code, $message = 'Failed' ) {
		return new WP_Error( 'atria_connector_supabase_error', $message, array( 'response_code' => $code, 'body' => array() ) );
	}

	private function timeout() {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	/** Seconds from now until a row's next try. */
	private function wait_of( $row ) {
		return strtotime( $row['next_retry_at'] . ' UTC' ) - time();
	}

	/** Put a row in the queue that is due now. */
	private function due_row( $id = 100, $type = 'order', $extra = array() ) {
		$key = 'order' === $type ? Atria_Connector_Sync_Queue::order_key( $id ) : Atria_Connector_Sync_Queue::customer_key( "c{$id}@example.test" );
		return $this->queue->insert(
			array_merge(
				array(
					'item_key'      => $key,
					'type'          => $type,
					'object_id'     => $id,
					'reference'     => (string) $id,
					'payload'       => array( 'status' => 'processing' ),
					'status'        => Atria_Connector_Sync_Queue::STATUS_RETRYING,
					'attempts'      => 1,
					'last_error'    => 'Timeout',
					'last_code'     => 0,
					'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
					'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 600 ),
					'updated_at'    => gmdate( 'Y-m-d H:i:s', time() - 600 ),
				),
				$extra
			)
		);
	}

	/* ---------- record_failure ---------- */

	public function test_the_first_failure_is_kept_and_retried_in_5_minutes() {
		$row = Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );

		$this->assertSame( 'order:100', $row['item_key'] );
		$this->assertSame( Atria_Connector_Sync_Queue::STATUS_RETRYING, $row['status'] );
		$this->assertSame( 1, $row['attempts'] );
		$this->assertSame( 'cURL error 28: Operation timed out', $row['last_error'] );
		$this->assertSame( 0, $row['last_code'] );
		$this->assertEqualsWithDelta( 5 * 60, $this->wait_of( $row ), 2 );
		$this->assertSame( array( 'status' => 'processing' ), $this->only_queue_row()['payload'] );
	}

	public function test_each_failure_waits_longer_then_needs_attention() {
		$waits = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$row     = Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );
			$waits[] = null === $row['next_retry_at'] ? null : (int) round( $this->wait_of( $row ) / 60 );
		}

		// 5 minutes, 30 minutes, 2 hours, 6 hours, 24 hours, then no more automatic tries.
		$this->assertSame( array( 5, 30, 120, 360, 1440, null ), $waits );
		$this->assertSame( Atria_Connector_Sync_Queue::STATUS_ATTENTION, $this->only_queue_row()['status'] );
		$this->assertSame( 6, $this->only_queue_row()['attempts'] );
	}

	public function test_the_same_order_stays_one_row() {
		Atria_Connector_Sync_Queue::record_failure( $this->order_item( 100 ), $this->timeout() );
		Atria_Connector_Sync_Queue::record_failure( $this->order_item( 100, 'completed' ), $this->http_error( 502, 'Bad gateway' ) );
		Atria_Connector_Sync_Queue::record_failure( $this->order_item( 101 ), $this->timeout() );

		$this->assertCount( 2, $this->queue->rows );
		$row = $this->queue->find_by_key( 'order:100' );
		$this->assertSame( 2, $row['attempts'] );
		$this->assertSame( 'Bad gateway', $row['last_error'] );
		$this->assertSame( 502, $row['last_code'] );
		$this->assertSame( array( 'status' => 'completed' ), $row['payload'], 'The latest status is kept.' );
	}

	#[DataProvider( 'errors' )]
	public function test_which_errors_retry_by_themselves( $error, $retries ) {
		$row = Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $error );

		$this->assertSame( $retries ? 'retrying' : 'attention', $row['status'] );
		$this->assertSame( $retries, null !== $row['next_retry_at'] );
	}

	public static function errors() {
		$http = fn( $code ) => new WP_Error( 'x', 'x', array( 'response_code' => $code ) );

		return array(
			'timeout (no response)'    => array( new WP_Error( 'http_request_failed', 'Timed out' ), true ),
			'not connected'            => array( new WP_Error( 'atria_connector_not_connected', 'Not connected' ), true ),
			'HTTP 500'                 => array( $http( 500 ), true ),
			'HTTP 502'                 => array( $http( 502 ), true ),
			'HTTP 503'                 => array( $http( 503 ), true ),
			'429 rate limited'         => array( $http( 429 ), true ),
			'408 request timeout'      => array( $http( 408 ), true ),
			'401 token not refreshed'  => array( $http( 401 ), true ),
			'400 bad request'          => array( $http( 400 ), false ),
			'404 not found'            => array( $http( 404 ), false ),
			'422 validation'           => array( $http( 422 ), false ),
		);
	}

	public function test_failures_are_logged_with_the_next_try() {
		Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );
		Atria_Connector_Sync_Queue::record_failure( $this->order_item( 101 ), $this->http_error( 422, 'Invalid order' ) );

		$warnings = Fake_WP::logged( 'warning' );
		$this->assertStringContainsString( 'Sync queue: order 100 failed (attempt 1): cURL error 28: Operation timed out. Retrying at ', $warnings[0] );
		$this->assertStringContainsString( 'Sync queue: order 101 failed (attempt 1): Invalid order. Needs attention.', $warnings[1] );
	}

	public function test_resolve_removes_the_row() {
		Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );

		Atria_Connector_Sync_Queue::resolve( 'order:100' );

		$this->assertSame( array(), $this->queue->rows );
		$this->assertContains( 'Sync queue: order 100 sent, removed from the queue.', Fake_WP::logged( 'info' ) );
	}

	public function test_resolving_something_not_queued_does_nothing() {
		Atria_Connector_Sync_Queue::resolve( 'order:999' );

		$this->assertSame( array(), Fake_WP::logged() );
	}

	public function test_customer_keys_ignore_case_and_spaces() {
		$this->assertSame( 'customer:jo@example.test', Atria_Connector_Sync_Queue::customer_key( ' Jo@Example.TEST ' ) );
	}

	/* ---------- run ---------- */

	public function test_run_a_row_that_is_gone() {
		$this->assertSame( 'not_found', Atria_Connector_Sync_Queue::run( 42 )['outcome'] );
	}

	public function test_run_with_no_handler_for_the_type_leaves_it() {
		$id = $this->due_row();

		$this->assertSame( 'failed', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
		$this->assertCount( 1, $this->queue->rows );
	}

	public function test_run_sent_removes_the_row() {
		$id = $this->due_row();
		Atria_Connector_Sync_Queue::register_handler( 'order', fn() => Atria_Connector_Sync_Queue::HANDLER_SENT );

		$this->assertSame( array( 'outcome' => 'synced', 'row' => null ), Atria_Connector_Sync_Queue::run( $id ) );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_run_failed_keeps_the_row_the_handler_updated() {
		$id = $this->due_row();
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function () {
				Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );
				return Atria_Connector_Sync_Queue::HANDLER_FAILED;
			}
		);

		$result = Atria_Connector_Sync_Queue::run( $id );

		$this->assertSame( 'failed', $result['outcome'] );
		$this->assertSame( 2, $result['row']['attempts'] );
		$this->assertEqualsWithDelta( 30 * 60, $this->wait_of( $result['row'] ), 2, 'The second wait.' );
	}

	public function test_run_missing_removes_the_row() {
		$id = $this->due_row();
		Atria_Connector_Sync_Queue::register_handler( 'order', fn() => Atria_Connector_Sync_Queue::HANDLER_MISSING );

		$this->assertSame( 'removed', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_run_busy_tries_again_in_2_minutes_without_counting_an_attempt() {
		$id = $this->due_row( 100, 'order', array( 'attempts' => 3 ) );
		Atria_Connector_Sync_Queue::register_handler( 'order', fn() => Atria_Connector_Sync_Queue::HANDLER_BUSY );

		$result = Atria_Connector_Sync_Queue::run( $id, true );

		$this->assertSame( 'busy', $result['outcome'] );
		$this->assertSame( 3, $result['row']['attempts'] );
		$this->assertEqualsWithDelta( 120, $this->wait_of( $result['row'] ), 2 );
	}

	public function test_a_manual_retry_starts_the_automatic_retries_over() {
		$id = $this->due_row( 100, 'order', array( 'status' => 'attention', 'attempts' => 6, 'next_retry_at' => null ) );
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function () {
				Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->timeout() );
				return Atria_Connector_Sync_Queue::HANDLER_FAILED;
			}
		);

		$row = Atria_Connector_Sync_Queue::run( $id, true )['row'];

		$this->assertSame( 'retrying', $row['status'] );
		$this->assertSame( 1, $row['attempts'] );
		$this->assertEqualsWithDelta( 5 * 60, $this->wait_of( $row ), 2 );
	}

	public function test_a_manual_retry_of_an_error_that_wont_fix_itself_still_needs_attention() {
		$id = $this->due_row( 100, 'order', array( 'status' => 'attention', 'attempts' => 1, 'next_retry_at' => null ) );
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function () {
				Atria_Connector_Sync_Queue::record_failure( $this->order_item(), $this->http_error( 422, 'Invalid order' ) );
				return Atria_Connector_Sync_Queue::HANDLER_FAILED;
			}
		);

		$this->assertSame( 'attention', Atria_Connector_Sync_Queue::run( $id, true )['row']['status'] );
	}

	public function test_the_handler_gets_the_row_with_its_payload() {
		$id   = $this->due_row();
		$seen = null;
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function ( $row ) use ( &$seen ) {
				$seen = $row;
				return Atria_Connector_Sync_Queue::HANDLER_SENT;
			}
		);

		Atria_Connector_Sync_Queue::run( $id );

		$this->assertSame( 100, $seen['object_id'] );
		$this->assertSame( array( 'status' => 'processing' ), $seen['payload'] );
	}

	/* ---------- sweep ---------- */

	public function test_the_sweep_does_nothing_when_not_connected() {
		$this->due_row();
		Atria_Connector_Sync_Queue::register_handler( 'order', fn() => Atria_Connector_Sync_Queue::HANDLER_SENT );

		$this->assertSame( 0, Atria_Connector_Sync_Queue::sweep() );
		$this->assertCount( 1, $this->queue->rows );
	}

	public function test_the_sweep_sends_only_rows_that_are_due() {
		$this->connect();
		$this->due_row( 1 );
		$this->due_row( 2, 'order', array( 'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() + 600 ) ) ); // not yet
		$this->due_row( 3, 'order', array( 'status' => 'attention', 'next_retry_at' => null ) );          // manual only
		$sent = array();
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function ( $row ) use ( &$sent ) {
				$sent[] = $row['object_id'];
				return Atria_Connector_Sync_Queue::HANDLER_SENT;
			}
		);

		$this->assertSame( 1, Atria_Connector_Sync_Queue::sweep() );
		$this->assertSame( array( 1 ), $sent );
		$this->assertCount( 2, $this->queue->rows );
	}

	public function test_the_sweep_sends_the_oldest_first_and_at_most_20() {
		$this->connect();
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->due_row( $i, 'order', array( 'next_retry_at' => gmdate( 'Y-m-d H:i:s', time() - 1000 + $i ) ) );
		}
		$sent = array();
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function ( $row ) use ( &$sent ) {
				$sent[] = $row['object_id'];
				return Atria_Connector_Sync_Queue::HANDLER_SENT;
			}
		);

		Atria_Connector_Sync_Queue::sweep();

		$this->assertSame( range( 1, 20 ), $sent );
		$this->assertCount( 5, $this->queue->rows, 'The rest wait for the next sweep.' );
	}

	public function test_the_sweep_is_scheduled_once() {
		Atria_Connector_Sync_Queue::schedule_sweep();
		$this->assertSame( 'recurring', Fake_WP::$scheduled[0]['fn'] );
		$this->assertSame( 5 * 60, Fake_WP::$scheduled[0]['interval'] );

		Fake_WP::$has_scheduled = true;
		Atria_Connector_Sync_Queue::schedule_sweep();
		$this->assertCount( 1, Fake_WP::$scheduled );
	}

	/* ---------- Orders hand off to the queue ---------- */

	private function store_settings() {
		$this->connect();
		$this->settings( array( 'allowed_order_statuses' => array( 'processing' ) ) );
		Fake_WP::$orders[100] = new Fake_Order( 100, array( 'customer_id' => 7 ) );
	}

	public function test_a_failed_order_is_kept_with_the_status_it_failed_at() {
		$this->store_settings();
		Fake_WP::respond( 503, array( 'message' => 'Service unavailable' ) );

		$this->assertSame( 'failed', ( new Atria_Connector_Orders() )->sync_order( 100, 'wc-processing' ) );

		$row = $this->only_queue_row();
		$this->assertSame( 'order', $row['type'] );
		$this->assertSame( '100', $row['reference'] );
		$this->assertSame( array( 'status' => 'processing' ), $row['payload'] );
		$this->assertSame( 503, $row['last_code'] );
	}

	public function test_an_order_with_no_settings_is_kept_too() {
		$this->connect();
		Fake_WP::$orders[100] = new Fake_Order( 100 );
		Fake_WP::respond( 500, array( 'message' => 'Down' ) ); // the settings fetch

		( new Atria_Connector_Orders() )->sync_order( 100, 'processing' );

		$row = $this->only_queue_row();
		$this->assertSame( 'The store settings could not be loaded from the API.', $row['last_error'] );
		$this->assertSame( 'retrying', $row['status'] );
	}

	public function test_a_retry_from_the_queue_sends_the_order_and_clears_the_row() {
		$this->store_settings();
		$orders = new Atria_Connector_Orders();
		$orders->register_hooks();
		Fake_WP::respond( 503 );
		$orders->sync_order( 100, 'processing' );

		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-1' ) );
		$result = Atria_Connector_Sync_Queue::run( $this->only_queue_row()['id'], true );

		$this->assertSame( 'synced', $result['outcome'] );
		$this->assertSame( array(), $this->queue->rows );
		$this->assertSame( 'ATR-1', Fake_WP::$orders[100]->get_meta( Atria_Connector_Meta::ORDER_CUSTOMER_ID ) );
	}

	public function test_a_retry_of_an_order_already_synced_clears_the_row_without_sending() {
		$this->store_settings();
		$orders = new Atria_Connector_Orders();
		$orders->register_hooks();
		Fake_WP::$orders[100]->update_meta_data( Atria_Connector_Meta::ORDER_CUSTOMER_ID, 'ATR-1' );
		$id = $this->due_row( 100 );

		$this->assertSame( 'synced', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
		$this->assertSame( array(), Fake_WP::$requests );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_a_retry_of_a_deleted_order_removes_the_row() {
		$this->connect();
		( new Atria_Connector_Orders() )->register_hooks();
		$id = $this->due_row( 999 );

		$this->assertSame( 'removed', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_a_retry_of_a_locked_order_waits() {
		$this->store_settings();
		( new Atria_Connector_Orders() )->register_hooks();
		Fake_WP::$options[ Atria_Connector_Orders::LOCK_PREFIX . '100' ] = time();
		$id = $this->due_row( 100 );

		$this->assertSame( 'busy', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
		$this->assertCount( 1, $this->queue->rows );
	}

	/* ---------- Loyalty sign-ups hand off to the queue ---------- */

	private function signup( $user_id = 7, $email = 'Member@Example.test' ) {
		Fake_WP::$transients[ Atria_Connector_Loyalty_Public::SYNC_DATA_PREFIX . 'abc' ] = array(
			'customer' => array( 'email' => $email, 'first_name' => 'Jo' ),
			'user_id'  => $user_id,
		);
	}

	public function test_a_failed_signup_is_kept_by_email_with_its_data() {
		$this->connect();
		$this->signup();
		Fake_WP::fail_transport();

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$row = $this->only_queue_row();
		$this->assertSame( 'customer:member@example.test', $row['item_key'] );
		$this->assertSame( 'Member@Example.test', $row['reference'] );
		$this->assertSame( 7, $row['object_id'] );
		$this->assertSame( array( 'customer' => array( 'email' => 'Member@Example.test', 'first_name' => 'Jo' ), 'user_id' => 7 ), $row['payload'] );
		$this->assertFalse( get_transient( Atria_Connector_Loyalty_Public::SYNC_DATA_PREFIX . 'abc' ), 'The queue keeps the data now.' );
	}

	public function test_a_signup_that_needs_attention_shows_the_form_again() {
		$this->connect();
		$this->signup();
		Fake_WP::$user_meta[7][ Atria_Connector_Meta::USER_LOYALTY_PENDING ] = time();
		Fake_WP::respond( 422, array( 'message' => 'Invalid phone' ) );

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertSame( 'attention', $this->only_queue_row()['status'] );
		$this->assertArrayNotHasKey( Atria_Connector_Meta::USER_LOYALTY_PENDING, Fake_WP::$user_meta[7] );
	}

	public function test_a_signup_still_retrying_keeps_the_pending_message() {
		$this->connect();
		$this->signup();
		Fake_WP::$user_meta[7][ Atria_Connector_Meta::USER_LOYALTY_PENDING ] = 123;
		Fake_WP::fail_transport();

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertSame( 123, Fake_WP::$user_meta[7][ Atria_Connector_Meta::USER_LOYALTY_PENDING ] );
	}

	public function test_a_retry_from_the_queue_sends_the_kept_data_and_clears_the_row() {
		$this->connect();
		$loyalty = new Atria_Connector_Loyalty_Public();
		$loyalty->register_hooks();
		$this->signup( 0 ); // a guest
		Fake_WP::fail_transport();
		$loyalty->sync_signup( 'abc' );

		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-9', 'created' => true ) );
		$result = Atria_Connector_Sync_Queue::run( $this->only_queue_row()['id'], true );

		$this->assertSame( 'synced', $result['outcome'] );
		$this->assertSame( array( 'customer' => array( 'email' => 'Member@Example.test', 'first_name' => 'Jo' ) ), Fake_WP::request_body( 1 ) );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_sending_the_form_again_clears_the_old_failure() {
		$this->connect();
		$this->signup();
		Fake_WP::fail_transport();
		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->signup( 7, 'member@example.test' ); // same email, any case
		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-9' ) );
		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertSame( array(), $this->queue->rows );
	}

	/* ---------- An existing member's points go in the loyalty log ---------- */

	private function signed_up( $member ) {
		$this->connect();
		$this->signup();
		Fake_WP::$users  = array( 7 );
		Fake_WP::$member = $member;
		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-9', 'created' => false ) );

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		return array_values( $this->loyalty_log->rows );
	}

	public function test_an_existing_balance_is_imported_once_after_signup() {
		$rows = $this->signed_up( array( 'barcode' => 'B1', 'balance' => 350 ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Points imported from existing loyalty account', $rows[0]['activity'] );
		$this->assertSame( array( 350, 0, 350 ), array( $rows[0]['points_earned'], $rows[0]['points_redeemed'], $rows[0]['balance'] ) );
		$this->assertSame( Atria_Connector_Loyalty_Log::SOURCE_IMPORT, $rows[0]['source'] );
		$this->assertSame( 'Member@Example.test', $rows[0]['email'] );
		$this->assertSame( 'yes', Fake_WP::$user_meta[7][ Atria_Connector_Meta::USER_POINTS_IMPORTED ] );
	}

	public function test_signing_up_again_does_not_import_again() {
		$this->signed_up( array( 'barcode' => 'B1', 'balance' => 350 ) );

		$this->signup();
		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-9', 'created' => false ) );
		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertCount( 1, $this->loyalty_log->rows );
	}

	public function test_a_negative_balance_is_imported_as_redeemed() {
		$rows = $this->signed_up( array( 'barcode' => 'B1', 'balance' => -20 ) );

		$this->assertSame( array( 0, 20, -20 ), array( $rows[0]['points_earned'], $rows[0]['points_redeemed'], $rows[0]['balance'] ) );
	}

	public function test_a_new_member_with_no_points_has_nothing_imported_and_is_not_checked_again() {
		$this->assertSame( array(), $this->signed_up( array( 'barcode' => 'B1', 'balance' => 0 ) ) );
		$this->assertSame( 'yes', Fake_WP::$user_meta[7][ Atria_Connector_Meta::USER_POINTS_IMPORTED ] );
	}

	public function test_when_atria_gives_no_balance_it_is_tried_at_the_next_signup() {
		$this->assertSame( array(), $this->signed_up( array( 'barcode' => 'B1', 'balance' => null ) ) );
		$this->assertArrayNotHasKey( Atria_Connector_Meta::USER_POINTS_IMPORTED, Fake_WP::$user_meta[7] );
	}

	public function test_not_a_member_has_nothing_imported() {
		$this->assertSame( array(), $this->signed_up( null ) );
	}

	public function test_a_guest_signup_has_nothing_imported() {
		$this->connect();
		$this->signup( 0 );
		Fake_WP::$member = array( 'barcode' => 'B1', 'balance' => 350 );
		Fake_WP::respond( 200, array( 'customer_id' => 'ATR-9' ) );

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertSame( array(), $this->loyalty_log->rows );
	}

	public function test_a_failed_signup_imports_nothing() {
		$this->connect();
		$this->signup();
		Fake_WP::$users  = array( 7 );
		Fake_WP::$member = array( 'barcode' => 'B1', 'balance' => 350 );
		Fake_WP::fail_transport();

		( new Atria_Connector_Loyalty_Public() )->sync_signup( 'abc' );

		$this->assertSame( array(), $this->loyalty_log->rows );
	}

	public function test_a_queue_row_without_data_is_removed() {
		$this->connect();
		( new Atria_Connector_Loyalty_Public() )->register_hooks();
		$id = $this->due_row( 5, 'customer', array( 'payload' => array() ) );

		$this->assertSame( 'removed', Atria_Connector_Sync_Queue::run( $id )['outcome'] );
	}
}
