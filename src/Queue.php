<?php
/**
 * Scheduler integration and retry policy.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Queue {
	public const HOOK = 'wh_hub_process_deliveries';
	private const GROUP = 'wh-hub';
	private const MAX_ATTEMPTS = 4;

	public function __construct( private DeliveryLog $log, private Endpoints $endpoints, private Transport $transport ) {}

	public static function schedule(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && did_action( 'action_scheduler_init' ) ) {
			if ( as_has_scheduled_action( self::HOOK, array(), self::GROUP )
				|| as_schedule_recurring_action( time(), 60, self::HOOK, array(), self::GROUP, true ) ) {
				if ( wp_next_scheduled( self::HOOK ) ) {
					wp_clear_scheduled_hook( self::HOOK );
				}
				return;
			}
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'wh_hub_minute', self::HOOK );
		}
	}

	public static function next(): int {
		$action = function_exists( 'as_next_scheduled_action' ) && did_action( 'action_scheduler_init' )
			? as_next_scheduled_action( self::HOOK, array(), self::GROUP )
			: false;
		return is_int( $action ) ? $action : (int) wp_next_scheduled( self::HOOK );
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}

	public function emit( array $event ): bool {
		$success = true;
		foreach ( $this->endpoints->all() as $id => $endpoint ) {
			if ( $endpoint['enabled'] && in_array( $event['type'], $endpoint['events'], true ) ) {
				if ( ! $this->log->enqueue( $id, $endpoint['destination'], $event ) ) {
					$success = false;
				}
			}
		}
		return $success;
	}

	public function test( string $id ): int {
		$endpoint = $this->endpoints->all()[ $id ] ?? null;
		if ( empty( $endpoint['enabled'] ) ) {
			return 0;
		}
		return $this->log->enqueue( $id, $endpoint['destination'], Event::create( 'hub.test', array() ) );
	}

	public function run(): void {
		update_option( 'wh_hub_worker_seen', time(), false );
		$deadline = microtime( true ) + 15;
		foreach ( $this->log->due( time() ) as $row ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$this->process( $row );
		}
		$this->log->prune( time() );
	}

	private function process( array $row ): void {
		$id      = (int) $row['id'];
		$token   = wp_generate_uuid4();
		$attempt = (int) $row['attempts'] + 1;
		if ( $attempt > self::MAX_ATTEMPTS ) {
			// An expired final attempt may have reached the receiver before the worker exited.
			$this->log->finish( $id, $row['claim'], 'failed', 0, 0, 0, 'Final worker lease expired' );
			return;
		}
		if ( ! $this->log->claim( $row, $token, time() ) ) {
			return;
		}

		$endpoint  = $this->endpoints->all()[ $row['endpoint_id'] ] ?? array();
		$connector = $this->endpoints->connector( $endpoint['connector'] ?? '' );
		$event     = json_decode( $row['payload'], true );
		if ( empty( $endpoint['enabled'] ) || $row['destination'] !== $endpoint['destination'] || null === $connector || ! is_array( $event ) ) {
			$this->log->finish( $id, $token, 'failed', 0, 0, 0, 'Destination changed, is disabled, or payload is invalid' );
			return;
		}

		$start = microtime( true );
		list( $code, $success, $detail ) = $this->transport->send( $connector, $endpoint, $event );
		$latency = (int) round( ( microtime( true ) - $start ) * 1000 );
		$retry   = $attempt < self::MAX_ATTEMPTS && ( 'Transport error' === $detail || 429 === $code || ( $code >= 500 && $code <= 599 ) );

		$status = $success ? 'delivered' : 'failed';
		$next   = 0;
		if ( $retry ) {
			$status = 'queued';
			$next   = time() + 60 * ( 2 ** ( $attempt - 1 ) );
		}
		$this->log->finish( $id, $token, $status, $next, $code, $latency, $detail );
	}
}
