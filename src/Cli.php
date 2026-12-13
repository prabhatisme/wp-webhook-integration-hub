<?php
/**
 * WP-CLI operations.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Cli {
	public function __construct( private Endpoints $endpoints, private DeliveryLog $log, private Queue $queue ) {}

	public function register(): void {
		\WP_CLI::add_command( 'wh-hub list', array( $this, 'endpoints' ), array( 'shortdesc' => 'List configured webhook endpoints.' ) );
		\WP_CLI::add_command(
			'wh-hub test',
			array( $this, 'test' ),
			array(
				'shortdesc' => 'Queue a signed test event.',
				'synopsis' => '<endpoint_id>',
			)
		);
		\WP_CLI::add_command(
			'wh-hub replay-failed',
			array( $this, 'replay' ),
			array(
				'shortdesc' => 'Requeue failed deliveries.',
				'synopsis' => '[--limit=<count>]',
			)
		);
		\WP_CLI::add_command( 'wh-hub health', array( $this, 'health' ), array( 'shortdesc' => 'Inspect queue health and scheduler status.' ) );
	}

	public function endpoints(): void {
		$items = array();
		foreach ( $this->endpoints->all() as $id => $endpoint ) {
			$items[] = array(
				'id'        => $id,
				'name'      => $endpoint['name'],
				'connector' => $endpoint['connector'],
				'enabled'   => $endpoint['enabled'] ? 'yes' : 'no',
				'events'    => implode( ', ', $endpoint['events'] ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $items, array( 'id', 'name', 'connector', 'enabled', 'events' ) );
	}

	public function test( array $args ): void {
		$id = $this->queue->test( $args[0] );
		if ( ! $id ) {
			\WP_CLI::error( 'Could not queue test. Check that the endpoint exists and is enabled.' );
		}
		\WP_CLI::success( 'Queued test delivery #' . $id );
	}

	public function replay( array $args, array $options ): void {
		$limit = filter_var(
			$options['limit'] ?? 25,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 200,
				),
			)
		);
		if ( false === $limit ) {
			\WP_CLI::error( 'Limit must be between 1 and 200.' );
		}

		$count = 0;
		foreach ( $this->log->failed( $limit ) as $id ) {
			$count += (int) $this->log->replay( (int) $id );
		}
		\WP_CLI::success( 'Requeued ' . $count . ' deliveries.' );
	}

	public function health(): void {
		$counts = $this->log->counts();
		if ( null === $counts ) {
			\WP_CLI::error( 'Delivery table is unavailable.' );
		}

		$next = Queue::next();
		$seen = (int) get_option( 'wh_hub_worker_seen', 0 );
		\WP_CLI::line( 'Next scheduled worker: ' . ( $next ? gmdate( DATE_ATOM, $next ) : 'none' ) );
		\WP_CLI::line( 'Last worker start: ' . ( $seen ? gmdate( DATE_ATOM, $seen ) : 'never' ) );
		foreach ( array( 'queued', 'running', 'delivered', 'failed' ) as $status ) {
			\WP_CLI::line( $status . ': ' . ( $counts[ $status ]->total ?? 0 ) );
		}
		if ( ! $next || $next < time() - 300 || ( $seen && $seen < time() - 300 ) ) {
			\WP_CLI::error( 'Queue scheduler is missing or overdue.' );
		}
	}
}
