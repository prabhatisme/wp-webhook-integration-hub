<?php
/**
 * Allowlisted event snapshots.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Event {
	public const TYPES = array( 'post.saved', 'order.status_changed', 'crm.updated' );

	/**
	 * Create an event snapshot.
	 *
	 * @param array<string, string|int> $data Event fields.
	 */
	public static function create( string $type, array $data ): array {
		return array(
			'id'          => wp_generate_uuid4(),
			'type'        => $type,
			'occurred_at'  => gmdate( DATE_ATOM ),
			'data'        => $data,
		);
	}

	public static function text( string $value ): string {
		return mb_substr( sanitize_text_field( $value ), 0, 250, 'UTF-8' );
	}
}
