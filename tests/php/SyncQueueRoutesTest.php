<?php
/**
 * Sync queue REST routes: the list (filters, paging, counts), retry and remove.
 *
 * @package Atria_Connector
 */

class SyncQueueRoutesTest extends Test_Case {

	private function admin() {
		return new Atria_Connector_Admin();
	}

	private function add_row( $id, $type = 'order', $status = 'retrying', $minutes_ago = 10 ) {
		$time = gmdate( 'Y-m-d H:i:s', time() - $minutes_ago * 60 );

		return $this->queue->insert(
			array(
				'item_key'      => 'order' === $type ? "order:{$id}" : "customer:c{$id}@example.test",
				'type'          => $type,
				'object_id'     => $id,
				'reference'     => 'order' === $type ? (string) $id : "c{$id}@example.test",
				'payload'       => 'order' === $type ? array( 'status' => 'processing' ) : array( 'customer' => array( 'email' => "c{$id}@example.test", 'phone' => '0400 000 000' ), 'user_id' => $id ),
				'status'        => $status,
				'attempts'      => 2,
				'last_error'    => 'Bad gateway',
				'last_code'     => 502,
				'next_retry_at' => 'retrying' === $status ? '2026-11-25 10:30:00' : null,
				'created_at'    => $time,
				'updated_at'    => $time,
			)
		);
	}

	private function list_queue( array $params = array() ) {
		return $this->rest_data( $this->admin()->get_sync_queue( new WP_REST_Request( $params ) ) );
	}

	/* ---------- GET /sync-queue ---------- */

	public function test_an_empty_queue() {
		$this->assertSame(
			array( 'items' => array(), 'total' => 0, 'counts' => array( 'retrying' => 0, 'attention' => 0 ) ),
			$this->list_queue( array( 'limit' => 20 ) )
		);
	}

	public function test_items_are_listed_latest_change_first_with_counts() {
		$this->add_row( 1, 'order', 'retrying', 30 );
		$this->add_row( 2, 'customer', 'attention', 5 );
		$this->add_row( 3, 'order', 'retrying', 60 );

		$data = $this->list_queue( array( 'limit' => 20 ) );

		$this->assertSame( array( 'c2@example.test', '1', '3' ), array_column( $data['items'], 'reference' ) );
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( array( 'retrying' => 2, 'attention' => 1 ), $data['counts'] );
	}

	public function test_an_item_has_iso_times_a_link_and_no_payload() {
		Fake_WP::$orders[1] = new Fake_Order( 1 );
		$this->add_row( 1 );

		$item = $this->list_queue( array( 'limit' => 20 ) )['items'][0];

		$this->assertArrayNotHasKey( 'payload', $item, 'Customer details stay on the server.' );
		$this->assertSame( '2026-11-25T10:30:00+00:00', $item['next_retry_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $item['updated_at'] );
		$this->assertStringContainsString( 'action=edit&id=1', $item['edit_url'] );
		$this->assertSame( array( 'id', 'type', 'reference', 'status', 'attempts', 'last_error', 'last_code', 'next_retry_at', 'created_at', 'updated_at', 'edit_url' ), array_keys( $item ) );
	}

	public function test_links_for_a_customer_a_guest_and_a_deleted_order() {
		$this->add_row( 7, 'customer' );
		$this->add_row( 0, 'customer', 'retrying', 20 ); // a guest
		$this->add_row( 99, 'order', 'retrying', 30 );   // order no longer exists

		$items = $this->list_queue( array( 'limit' => 20 ) )['items'];

		$this->assertStringContainsString( 'user_id=7', $items[0]['edit_url'] );
		$this->assertSame( '', $items[1]['edit_url'] );
		$this->assertSame( '', $items[2]['edit_url'] );
	}

	public function test_an_item_that_needs_attention_has_no_next_try() {
		$this->add_row( 1, 'order', 'attention' );

		$this->assertNull( $this->list_queue( array( 'limit' => 20 ) )['items'][0]['next_retry_at'] );
	}

	public function test_filters_by_status_and_type() {
		$this->add_row( 1, 'order', 'retrying' );
		$this->add_row( 2, 'order', 'attention' );
		$this->add_row( 3, 'customer', 'attention' );

		$this->assertSame( 2, $this->list_queue( array( 'limit' => 20, 'status' => 'attention' ) )['total'] );
		$this->assertSame( 1, $this->list_queue( array( 'limit' => 20, 'status' => 'attention', 'type' => 'customer' ) )['total'] );
		$this->assertSame( 3, $this->list_queue( array( 'limit' => 20, 'status' => 'nonsense', 'type' => 'product' ) )['total'], 'Unknown filters are ignored.' );
	}

	public function test_search_matches_part_of_the_reference_any_case() {
		$this->add_row( 9572 );
		$this->add_row( 9570 );
		$this->add_row( 7, 'customer' ); // c7@example.test

		$this->assertSame( array( '9572' ), array_column( $this->list_queue( array( 'limit' => 20, 'search' => '9572' ) )['items'], 'reference' ) );
		$this->assertSame( 2, $this->list_queue( array( 'limit' => 20, 'search' => '957' ) )['total'] );
		$this->assertSame( array( 'c7@example.test' ), array_column( $this->list_queue( array( 'limit' => 20, 'search' => 'C7@EXAMPLE' ) )['items'], 'reference' ) );
	}

	public function test_search_matches_the_last_error() {
		$this->add_row( 1 );
		$this->queue->update( 1, array( 'last_error' => 'cURL error 28: Operation timed out' ) );
		$this->add_row( 2 );

		$this->assertSame( array( '1' ), array_column( $this->list_queue( array( 'limit' => 20, 'search' => 'timed out' ) )['items'], 'reference' ) );
	}

	public function test_search_with_filters_and_no_match() {
		$this->add_row( 1, 'order', 'retrying' );
		$this->add_row( 2, 'order', 'attention' );

		$this->assertSame( 0, $this->list_queue( array( 'limit' => 20, 'search' => 'nothing like this' ) )['total'] );
		$this->assertSame( 1, $this->list_queue( array( 'limit' => 20, 'search' => 'Bad gateway', 'status' => 'attention' ) )['total'] );
	}

	public function test_blank_or_html_search_is_cleaned() {
		$this->add_row( 1 );

		$this->assertSame( 1, $this->list_queue( array( 'limit' => 20, 'search' => '   ' ) )['total'], 'Blank: no search.' );
		$this->assertSame( 1, $this->list_queue( array( 'limit' => 20, 'search' => '<b>Bad</b>' ) )['total'], 'Tags are stripped.' );
	}

	public function test_counts_are_for_the_whole_queue_whatever_the_filter() {
		$this->add_row( 1, 'order', 'retrying' );
		$this->add_row( 2, 'customer', 'attention' );

		$this->assertSame( array( 'retrying' => 1, 'attention' => 1 ), $this->list_queue( array( 'limit' => 20, 'type' => 'order' ) )['counts'] );
	}

	public function test_paging() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->add_row( $i, 'order', 'retrying', $i );
		}

		$data = $this->list_queue( array( 'limit' => 2, 'offset' => 2 ) );

		$this->assertSame( array( '3', '4' ), array_column( $data['items'], 'reference' ) );
		$this->assertSame( 5, $data['total'] );
	}

	public function test_the_page_size_is_kept_between_1_and_100() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->add_row( $i );
		}

		$this->assertCount( 1, $this->list_queue( array( 'limit' => 0 ) )['items'] );
		$this->assertCount( 3, $this->list_queue( array( 'limit' => 5000 ) )['items'] );
	}

	public function test_ids_only_lists_every_id_for_retry_all() {
		$a = $this->add_row( 1, 'order', 'retrying', 5 );
		$b = $this->add_row( 2, 'customer', 'attention', 10 );

		$this->assertSame( array( 'ids' => array( $a, $b ) ), $this->list_queue( array( 'ids_only' => 'true' ) ) );
		$this->assertSame( array( 'ids' => array( $b ) ), $this->list_queue( array( 'ids_only' => '1', 'status' => 'attention' ) ) );
	}

	/* ---------- POST /sync-queue/{id}/retry ---------- */

	public function test_retry_when_not_connected_is_a_400() {
		$id = $this->add_row( 1 );

		$this->assertRestError( 'atria_connector_not_connected', 400, $this->admin()->retry_sync_queue_item( new WP_REST_Request( array( 'id' => $id ) ) ) );
	}

	public function test_retry_of_something_gone_is_a_404() {
		$this->connect();

		$this->assertRestError( 'atria_connector_sync_queue_not_found', 404, $this->admin()->retry_sync_queue_item( new WP_REST_Request( array( 'id' => 42 ) ) ) );
	}

	public function test_a_retry_that_syncs() {
		$this->connect();
		$id = $this->add_row( 1 );
		Atria_Connector_Sync_Queue::register_handler( 'order', fn() => Atria_Connector_Sync_Queue::HANDLER_SENT );

		$data = $this->rest_data( $this->admin()->retry_sync_queue_item( new WP_REST_Request( array( 'id' => (string) $id ) ) ) );

		$this->assertSame( array( 'outcome' => 'synced', 'item' => null ), $data );
		$this->assertSame( array(), $this->queue->rows );
	}

	public function test_a_retry_that_fails_again_returns_the_updated_item() {
		$this->connect();
		$id = $this->add_row( 1, 'order', 'attention' );
		Atria_Connector_Sync_Queue::register_handler(
			'order',
			function () {
				Atria_Connector_Sync_Queue::record_failure(
					array( 'type' => 'order', 'key' => 'order:1', 'object_id' => 1, 'reference' => '1', 'payload' => array( 'status' => 'processing' ) ),
					new WP_Error( 'http_request_failed', 'Timed out' )
				);
				return Atria_Connector_Sync_Queue::HANDLER_FAILED;
			}
		);

		$data = $this->rest_data( $this->admin()->retry_sync_queue_item( new WP_REST_Request( array( 'id' => $id ) ) ) );

		$this->assertSame( 'failed', $data['outcome'] );
		$this->assertSame( 'retrying', $data['item']['status'], 'A manual retry starts the automatic retries over.' );
		$this->assertSame( 1, $data['item']['attempts'] );
		$this->assertSame( 'Timed out', $data['item']['last_error'] );
	}

	/* ---------- DELETE /sync-queue/{id} ---------- */

	public function test_remove_an_item() {
		$id = $this->add_row( 1 );
		$this->add_row( 2 );

		$this->assertSame( array( 'id' => $id ), $this->rest_data( $this->admin()->delete_sync_queue_item( new WP_REST_Request( array( 'id' => $id ) ) ) ) );
		$this->assertCount( 1, $this->queue->rows );
		$this->assertContains( 'Sync queue: order 1 removed by user #1.', Fake_WP::logged( 'info' ) );
	}

	public function test_remove_something_gone_is_a_404() {
		$this->assertRestError( 'atria_connector_sync_queue_not_found', 404, $this->admin()->delete_sync_queue_item( new WP_REST_Request( array( 'id' => 42 ) ) ) );
	}
}
