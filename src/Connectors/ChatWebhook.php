<?php
/**
 * Slack and Discord incoming webhooks.
 *
 * @package WebhookHub
 */

namespace WebhookHub\Connectors;

final class ChatWebhook extends GenericWebhook {
	public function __construct( private string $provider ) {}

	public function accepts( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 'slack' === $this->provider ) {
			return 'hooks.slack.com' === $host && str_starts_with( $path, '/services/' ) && parent::accepts( $url );
		}

		return 'discord.com' === $host && str_starts_with( $path, '/api/webhooks/' ) && parent::accepts( $url );
	}

	public function payload( array $event ): array {
		// Use the system event name and ID so user text cannot create mentions or links.
		$message = sprintf( 'WordPress event %s (%s)', $event['type'], $event['id'] );
		return 'slack' === $this->provider
			? array(
				'text' => $message,
				'mrkdwn' => false,
			)
			: array(
				'content' => $message,
				'allowed_mentions' => array( 'parse' => array() ),
			);
	}
}
