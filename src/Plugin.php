<?php
/**
 * WordPress hooks and lifecycle.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Plugin {
	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( 'Activate Webhook Integration Hub separately on each site.' );
		}

		global $wpdb;
		if ( ! ( new DeliveryLog( $wpdb ) )->install() ) {
			wp_die( 'Webhook Integration Hub could not create its delivery table.' );
		}
	}

	public static function deactivate(): void {
		Queue::unschedule();
	}

	public static function boot(): void {
		global $wpdb;
		$log       = new DeliveryLog( $wpdb );
		$endpoints = new Endpoints();
		$queue     = new Queue( $log, $endpoints, new Transport() );
		$admin     = new Admin( $endpoints, $log, $queue );
		$ingest    = new Ingest( $queue );

		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules['wh_hub_minute'] = array(
					'interval' => 60,
					'display' => 'Webhook Hub every minute',
				);
				return $schedules;
			}
		);
		add_action( 'init', array( Queue::class, 'schedule' ), 20 );
		add_action( Queue::HOOK, array( $queue, 'run' ) );
		add_action( 'admin_menu', array( $admin, 'menu' ) );
		add_action( 'admin_post_wh_hub_save', array( $admin, 'save' ) );
		add_action( 'admin_post_wh_hub_replay', array( $admin, 'replay' ) );
		add_action( 'admin_post_wh_hub_test', array( $admin, 'test' ) );
		add_action( 'application_password_did_authenticate', array( $ingest, 'identify' ) );
		add_action( 'rest_api_init', array( $ingest, 'register' ) );

		add_action(
			'save_post_post',
			static function ( int $id, \WP_Post $post, bool $update ) use ( $queue ): void {
				if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || 'publish' !== $post->post_status || wp_is_post_revision( $id ) ) {
					return;
				}

				$event = Event::create(
					'post.saved',
					array(
						'post_id' => $id,
						'title' => Event::text( $post->post_title ),
						'operation' => $update ? 'updated' : 'created',
					)
				);
				if ( ! $queue->emit( $event ) ) {
					do_action( 'wh_hub_enqueue_failed', $event['id'] );
				}
			},
			10,
			3
		);
		add_action(
			'woocommerce_order_status_changed',
			static function ( int $id, string $from, string $to ) use ( $queue ): void {
				$event = Event::create(
					'order.status_changed',
					array(
						'order_id' => $id,
						'from' => sanitize_key( $from ),
						'to' => sanitize_key( $to ),
					)
				);
				if ( ! $queue->emit( $event ) ) {
					do_action( 'wh_hub_enqueue_failed', $event['id'] );
				}
			},
			10,
			3
		);

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new Cli( $endpoints, $log, $queue ) )->register();
		}
	}
}
