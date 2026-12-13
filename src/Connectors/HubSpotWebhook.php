<?php
/**
 * HubSpot workflow trigger payload.
 *
 * @package WebhookHub
 */

namespace WebhookHub\Connectors;

final class HubSpotWebhook extends GenericWebhook {
	public function payload( array $event ): array {
		return array(
			'event_id' => $event['id'],
			'event_type' => $event['type'],
			'occurred_at' => $event['occurred_at'],
		) + $event['data'];
	}
}
