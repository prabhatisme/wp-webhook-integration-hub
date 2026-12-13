<?php
/**
 * Destination payload contract.
 *
 * @package WebhookHub
 */

namespace WebhookHub\Connectors;

interface ConnectorInterface {
	public function accepts( string $url ): bool;

	/**
	 * Map the envelope to the receiver schema.
	 *
	 * @param array<string, mixed> $event Event envelope.
	 */
	public function payload( array $event ): array;
}
