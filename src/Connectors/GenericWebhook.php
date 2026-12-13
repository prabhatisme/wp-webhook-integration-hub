<?php
/**
 * Generic JSON webhook.
 *
 * @package WebhookHub
 */

namespace WebhookHub\Connectors;

class GenericWebhook implements ConnectorInterface {
	public function accepts( string $url ): bool {
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || false === wp_http_validate_url( $url ) ) {
			return false;
		}

		// Core allows the site's own hostname. Delivery endpoints must still resolve publicly.
		$addresses = gethostbynamel( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! $addresses ) {
			return false;
		}
		foreach ( $addresses as $address ) {
			if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
				return false;
			}
		}

		return true;
	}

	public function payload( array $event ): array {
		return $event;
	}
}
