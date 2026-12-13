<?php
/**
 * Google Apps Script web app destination.
 *
 * @package WebhookHub
 */

namespace WebhookHub\Connectors;

final class SheetsWebhook extends GenericWebhook {
	public function accepts( string $url ): bool {
		return 'script.google.com' === wp_parse_url( $url, PHP_URL_HOST )
			&& 1 === preg_match( '~^/macros/s/[A-Za-z0-9_-]+/exec$~D', (string) wp_parse_url( $url, PHP_URL_PATH ) )
			&& parent::accepts( $url );
	}
}
