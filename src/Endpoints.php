<?php
/**
 * Endpoint configuration and connector lookup.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

use WebhookHub\Connectors\ChatWebhook;
use WebhookHub\Connectors\ConnectorInterface;
use WebhookHub\Connectors\GenericWebhook;
use WebhookHub\Connectors\HubSpotWebhook;
use WebhookHub\Connectors\SheetsWebhook;

final class Endpoints {
	public const LABELS = array(
		'generic'   => 'Generic webhook',
		'slack'     => 'Slack',
		'discord'   => 'Discord',
		'hubspot'   => 'HubSpot workflow',
		'sheets'    => 'Google Sheets',
	);

	public function all(): array {
		return get_option( 'wh_hub_endpoints', array() );
	}

	public function save( string $id, array $input ): string|\WP_Error {
		$endpoints = $this->all();
		$existing  = $endpoints[ $id ] ?? null;
		if ( '' !== $id && null === $existing ) {
			return new \WP_Error( 'endpoint_missing', 'Endpoint not found.' );
		}

		$connector = $this->connector( $input['connector'] );
		if ( '' === $input['name'] || null === $connector || ! $connector->accepts( $input['url'] ) || array() === $input['events'] ) {
			return new \WP_Error( 'endpoint_invalid', 'Provide a name, an allowed public HTTPS URL, and at least one event.' );
		}

		$secret = $input['secret'];
		if ( '' !== $secret && 1 !== preg_match( '/\A[A-Za-z0-9_-]{32,256}\z/', $secret ) ) {
			return new \WP_Error( 'endpoint_secret', 'Signing secrets must contain 32–256 letters, numbers, hyphens, or underscores.' );
		}

		$id = '' === $id ? wp_generate_uuid4() : $id;
		$input['secret'] = '' === $secret ? ( $existing['secret'] ?? bin2hex( random_bytes( 32 ) ) ) : $secret;
		// Changing the receiver invalidates queued snapshots for the old receiver.
		$input['destination'] = ( $existing['url'] ?? null ) === $input['url'] && $existing['connector'] === $input['connector']
			? $existing['destination']
			: wp_generate_uuid4();
		if ( $existing === $input ) {
			return $id;
		}
		$endpoints[ $id ] = $input;
		return update_option( 'wh_hub_endpoints', $endpoints, false ) ? $id : new \WP_Error( 'endpoint_write', 'Endpoint settings could not be saved.' );
	}

	public function connector( string $type ): ?ConnectorInterface {
		return match ( $type ) {
			'generic' => new GenericWebhook(),
			'slack', 'discord' => new ChatWebhook( $type ),
			'hubspot' => new HubSpotWebhook(),
			'sheets' => new SheetsWebhook(),
			default => null,
		};
	}
}
