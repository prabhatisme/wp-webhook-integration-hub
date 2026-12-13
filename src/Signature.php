<?php
/**
 * Webhook signing contract.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

final class Signature {
	public static function sign( string $secret, int $timestamp, string $body ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	public static function verify( string $secret, string $timestamp, string $body, string $signature, int $now ): bool {
		return '' !== $secret
			&& 1 === preg_match( '/^[0-9]{1,12}$/D', $timestamp )
			&& abs( $now - (int) $timestamp ) <= 300
			&& hash_equals( self::sign( $secret, (int) $timestamp, $body ), $signature );
	}
}
