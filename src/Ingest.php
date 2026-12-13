<?php
/**
 * Application Password authenticated CRM event ingress.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Ingest {
	private int $authenticated_user = 0;

	public function __construct( private Queue $queue ) {}

	public function identify( \WP_User $user ): void {
		$this->authenticated_user = $user->ID;
	}

	public function register(): void {
		register_rest_route(
			'wh-hub/v1',
			'/ingest',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'permission' ),
				'callback'            => array( $this, 'receive' ),
			)
		);
	}

	public function permission(): bool|\WP_Error {
		$user_id = get_current_user_id();
		if ( ! $user_id || $this->authenticated_user !== $user_id ) {
			return new \WP_Error( 'wh_hub_authentication', 'Authenticate with a WordPress Application Password.', array( 'status' => 401 ) );
		}

		// Administrators can delegate only this route via a dedicated capability.
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'wh_hub_ingest' ) ) {
			return new \WP_Error( 'wh_hub_forbidden', 'This account cannot submit CRM events.', array( 'status' => 403 ) );
		}

		return true;
	}

	public function receive( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( strlen( $request->get_body() ) > 8192 ) {
			return new \WP_Error( 'wh_hub_size', 'Payload exceeds 8 KiB.', array( 'status' => 413 ) );
		}

		if ( ! $request->is_json_content_type() ) {
			return new \WP_Error( 'wh_hub_content_type', 'Send application/json.', array( 'status' => 415 ) );
		}

		$data = $request->get_json_params();
		if ( ! is_array( $data ) || ! is_string( $data['external_id'] ?? null ) || ! is_string( $data['status'] ?? null )
			|| ! is_string( $data['event_id'] ?? null ) || ! wp_is_uuid( $data['event_id'], 4 ) ) {
			return new \WP_Error( 'wh_hub_payload', 'Send event_id (UUID v4), external_id, and status.', array( 'status' => 400 ) );
		}

		$fields = array(
			'external_id' => Event::text( $data['external_id'] ),
			'status' => Event::text( $data['status'] ),
		);
		if ( in_array( '', $fields, true ) ) {
			return new \WP_Error( 'wh_hub_payload', 'External ID and status must contain text.', array( 'status' => 400 ) );
		}

		$event       = Event::create( 'crm.updated', $fields );
		$event['id'] = strtolower( $data['event_id'] );
		if ( ! $this->queue->emit( $event ) ) {
			return new \WP_Error( 'wh_hub_queue', 'Could not queue all deliveries. Retry with the same event ID.', array( 'status' => 503 ) );
		}

		return new \WP_REST_Response( array( 'event_id' => $event['id'] ), 202 );
	}
}
