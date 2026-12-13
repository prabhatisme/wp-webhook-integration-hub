<?php

use PHPUnit\Framework\TestCase;
use WebhookHub\Connectors\ConnectorInterface;
use WebhookHub\DeliveryLog;
use WebhookHub\Endpoints;
use WebhookHub\Event;
use WebhookHub\Queue;
use WebhookHub\Signature;
use WebhookHub\Transport;

final class IntegrationTest extends TestCase {
	private const SECRET = 'test-only-shared-secret-32-bytes-long';
	private DeliveryLog $log;
	private Endpoints $endpoints;
	private Queue $queue;
	private array $requests = array();
	private array $responses = array();

	public static function setUpBeforeClass(): void {
		$load = getenv( 'WH_HUB_TEST_WP_LOAD' );
		if ( ! $load || ! is_file( $load ) ) {
			throw new RuntimeException( 'Set WH_HUB_TEST_WP_LOAD to wp-load.php in a disposable WordPress install.' );
		}
		require $load;
		if ( ! function_exists( 'wp_get_environment_type' ) || 'local' !== wp_get_environment_type()
			|| ! has_action( Queue::HOOK ) ) {
			throw new RuntimeException( 'Use an activated test plugin and WP_ENVIRONMENT_TYPE=local.' );
		}
	}

	protected function setUp(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'wh_delivery_logs' ) );
		delete_option( 'wh_hub_endpoints' );
		$this->log = new DeliveryLog( $wpdb );
		$this->endpoints = new Endpoints();
		$this->queue = new Queue( $this->log, $this->endpoints, new Transport() );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		wp_set_current_user( 0 );
	}

	public function http( mixed $pre, array $args, string $url ): array {
		$this->requests[] = array( $args, $url );
		$response = array_shift( $this->responses ) ?? 204;
		return is_array( $response ) ? $response : array( 'response' => array( 'code' => $response ) );
	}

	public function test_scheduler_uses_the_available_runner(): void {
		Queue::schedule();
		self::assertGreaterThan( 0, Queue::next() );
		if ( function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' ) ) {
			self::assertTrue( as_has_scheduled_action( Queue::HOOK, array(), 'wh-hub' ) );
			self::assertFalse( wp_next_scheduled( Queue::HOOK ) );
		} else {
			self::assertIsInt( wp_next_scheduled( Queue::HOOK ) );
		}
	}

	public function test_text_keeps_multibyte_characters_at_the_length_limit(): void {
		self::assertSame( str_repeat( 'é', 250 ), Event::text( '<i>' . str_repeat( 'é', 251 ) . '</i>' ) );
	}

	public function test_private_destinations_are_rejected_even_on_the_site_hostname(): void {
		$home = get_option( 'home' );
		update_option( 'home', 'https://127.0.0.1' );
		try {
			$connector = $this->endpoints->connector( 'generic' );
			self::assertFalse( $connector->accepts( 'https://127.0.0.1/ingest' ) );
			self::assertFalse( $connector->accepts( 'https://169.254.169.254/ingest' ) );
			self::assertFalse( $connector->accepts( 'http://1.1.1.1/ingest' ) );
		} finally {
			update_option( 'home', $home );
		}
	}

	public function test_post_hook_queues_without_http_and_worker_signs_sanitized_payload(): void {
		$this->endpoint();
		$post_id = wp_insert_post( array( 'post_title' => '<b>News</b>', 'post_type' => 'post', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post_id );
		self::assertSame( array(), $this->requests );
		self::assertSame( 'queued', $this->latest()['status'] );
		$this->queue->run();

		list( $request ) = $this->requests[0];
		$event = json_decode( $request['body'], true );
		self::assertSame( array( 'post_id' => $post_id, 'title' => 'News', 'operation' => 'created' ), $event['data'] );
		self::assertSame( 'post.saved', $event['type'] );
		self::assertSame( $event['id'], $request['headers']['X-WP-Hub-Event-ID'] );
		self::assertTrue( Signature::verify(
			self::SECRET,
			$request['headers']['X-WP-Hub-Timestamp'],
			$request['body'],
			$request['headers']['X-WP-Hub-Signature'],
			time()
		) );
		self::assertSame( 'delivered', $this->latest()['status'] );
		self::assertSame( 204, (int) $this->latest()['http_code'] );
	}

	public function test_retry_backoff_dead_letter_and_replay_preserve_event_identity(): void {
		$this->responses = array( 429, 503, 502, 500, 204 );
		$delivery = $this->queue->test( $this->endpoint() );
		self::assertGreaterThan( 0, $delivery );

		foreach ( array( 60, 120, 240 ) as $index => $delay ) {
			$start = time();
			$this->queue->run();
			$row = $this->latest();
			self::assertSame( 'queued', $row['status'] );
			self::assertSame( $index + 1, (int) $row['attempts'] );
			self::assertGreaterThanOrEqual( $start + $delay, (int) $row['available_at'] );
			self::assertLessThanOrEqual( time() + $delay, (int) $row['available_at'] );
			$this->queue->run();
			self::assertCount( $index + 1, $this->requests );
			$this->make_due( $delivery );
		}
		$this->queue->run();

		self::assertSame( 'failed', $this->latest()['status'] );
		self::assertSame( 4, (int) $this->latest()['attempts'] );
		self::assertTrue( $this->log->replay( $delivery ) );
		self::assertFalse( $this->log->replay( $delivery ) );
		$this->queue->run();
		self::assertSame( 'delivered', $this->latest()['status'] );
		self::assertSame( $this->requests[0][0]['body'], $this->requests[4][0]['body'] );
	}

	public function test_client_error_is_terminal_and_order_payload_excludes_customer_data(): void {
		$this->responses = array( 400 );
		$this->endpoint();
		do_action( 'woocommerce_order_status_changed', 55, 'pending', 'processing', new stdClass() );
		$this->queue->run();
		self::assertSame( 'failed', $this->latest()['status'] );
		self::assertSame( 1, (int) $this->latest()['attempts'] );
		$event = json_decode( $this->requests[0][0]['body'], true );
		self::assertSame( array( 'order_id' => 55, 'from' => 'pending', 'to' => 'processing' ), $event['data'] );
	}

	public function test_expired_worker_cannot_commit_over_a_new_lease(): void {
		$delivery = $this->queue->test( $this->endpoint() );
		$now = time();
		$row = $this->latest();
		self::assertTrue( $this->log->claim( $row, wp_generate_uuid4(), $now ) );
		self::assertFalse( $this->log->claim( $row, wp_generate_uuid4(), $now ) );
		$stale = $this->latest()['claim'];
		$this->make_due( $delivery );
		$this->queue->run();
		$this->log->finish( $delivery, $stale, 'failed', 0, 500, 5, 'late' );
		self::assertSame( 'delivered', $this->latest()['status'] );
		self::assertSame( 2, (int) $this->latest()['attempts'] );
	}

	public function test_ingest_requires_an_application_password_with_capability_and_deduplicates(): void {
		$this->endpoint();
		$request = new WP_REST_Request( 'POST', '/wh-hub/v1/ingest' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array(
			'event_id' => wp_generate_uuid4(),
			'external_id' => '<i>crm-55</i>',
			'status' => 'active',
			'email' => 'omitted@example.com',
		) ) );
		self::assertSame( 401, rest_do_request( $request )->get_status() );

		$name = 'hub-test-' . wp_generate_password( 10, false );
		$id = wp_create_user( $name, wp_generate_password() );
		self::assertIsInt( $id );
		$user = get_user_by( 'id', $id );
		wp_set_current_user( $id );
		self::assertSame( 401, rest_do_request( $request )->get_status() );

		list( $password ) = WP_Application_Passwords::create_new_application_password( $id, array( 'name' => 'test' ) );
		$remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		add_filter( 'application_password_is_api_request', '__return_true' );
		try {
			self::assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, $name, $password ) );
			self::assertSame( 403, rest_do_request( $request )->get_status() );
			$user->add_cap( 'wh_hub_ingest' );
			wp_set_current_user( 0 );
			wp_set_current_user( $id );
			self::assertSame( 202, rest_do_request( $request )->get_status() );
			self::assertSame( 202, rest_do_request( $request )->get_status() );
			self::assertCount( 1, $this->log->recent( 0 ) );
			$event = json_decode( $this->latest()['payload'], true );
			self::assertSame( array( 'external_id' => 'crm-55', 'status' => 'active' ), $event['data'] );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_true' );
			if ( null === $remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $remote_addr;
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $id );
		}
	}

	public function test_connector_payloads_and_sheets_acknowledgement(): void {
		$event = Event::create( 'crm.updated', array( 'external_id' => 'crm-55', 'status' => 'active' ) );
		$slack = $this->endpoints->connector( 'slack' )->payload( $event );
		self::assertArrayHasKey( 'text', $slack );
		$discord = $this->endpoints->connector( 'discord' )->payload( $event );
		self::assertSame( array(), $discord['allowed_mentions']['parse'] );
		$hubspot = $this->endpoints->connector( 'hubspot' )->payload( $event );
		self::assertSame( 'crm-55', $hubspot['external_id'] );
		self::assertSame( $event['id'], $hubspot['event_id'] );

		$endpoint = array(
			'url' => 'https://script.google.com/macros/s/example/exec',
			'secret' => self::SECRET,
			'connector' => 'sheets',
		);
		$this->responses = array(
			array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'https://script.googleusercontent.com/macros/echo?test=1' ) ),
			array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true}' ),
		);
		$connector = $this->createMock( ConnectorInterface::class );
		$connector->method( 'accepts' )->willReturn( true );
		$connector->method( 'payload' )->willReturn( $event );
		$result = (new Transport())->send( $connector, $endpoint, $event );
		self::assertSame( array( 200, true, '' ), $result );
		self::assertSame( 'POST', $this->requests[0][0]['method'] );
		self::assertSame( 'GET', $this->requests[1][0]['method'] );
		self::assertArrayNotHasKey( 'X-WP-Hub-Signature', $this->requests[1][0]['headers'] );
	}

	private function endpoint(): string {
		$endpoint = $this->endpoints->save(
			'',
			array(
				'url' => 'https://1.1.1.1/webhooks',
				'name' => 'Integration receiver',
				'secret' => self::SECRET,
				'connector' => 'generic',
				'events' => Event::TYPES,
				'enabled' => true,
			)
		);
		self::assertIsString( $endpoint );
		return $endpoint;
	}

	private function latest(): array {
		return $this->log->recent( 0 )[0];
	}

	private function make_due( int $delivery ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'wh_delivery_logs', array( 'available_at' => time() - 1 ), array( 'id' => $delivery ) );
	}
}
