<?php
/**
 * Signed outbound HTTP and provider acknowledgement.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

use WebhookHub\Connectors\ConnectorInterface;

final class Transport {
	/**
	 * Send a delivery attempt.
	 *
	 * @return array{int, bool, string} HTTP status, success and outcome.
	 */
	public function send( ConnectorInterface $connector, array $endpoint, array $event ): array {
		if ( ! $connector->accepts( $endpoint['url'] ) ) {
			return array( 0, false, 'Destination is unavailable or disallowed' );
		}

		$body = wp_json_encode( $connector->payload( $event ) );
		if ( false === $body ) {
			return array( 0, false, 'JSON encoding failed' );
		}

		$timestamp = time();
		$args = array(
			'timeout'             => 5,
			'redirection'         => 0,
			'limit_response_size' => 1024,
			'headers'             => array(
				'Content-Type'       => 'application/json',
				'X-WP-Hub-Timestamp' => (string) $timestamp,
				'X-WP-Hub-Signature' => Signature::sign( $endpoint['secret'], $timestamp, $body ),
				'X-WP-Hub-Event-ID'  => $event['id'],
			),
			'body'                => $body,
		);
		if ( 'sheets' === $endpoint['connector'] ) {
			// Apps Script doPost exposes query parameters and the body, but omits request headers.
			$endpoint['url'] = add_query_arg(
				array(
					'ts' => $timestamp,
					'sig' => $args['headers']['X-WP-Hub-Signature'],
				),
				$endpoint['url']
			);
		}

		$response = wp_safe_remote_post( $endpoint['url'], $args );
		if ( is_wp_error( $response ) ) {
			return array( 0, false, 'Transport error' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 'sheets' === $endpoint['connector'] && in_array( $code, array( 302, 303 ), true ) ) {
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( is_string( $location ) && 'script.googleusercontent.com' === wp_parse_url( $location, PHP_URL_HOST )
				&& 'https' === wp_parse_url( $location, PHP_URL_SCHEME ) ) {
				$response = wp_safe_remote_get(
					$location,
					array(
						'timeout' => 5,
						'redirection' => 0,
						'limit_response_size' => 1024,
					)
				);
				if ( is_wp_error( $response ) ) {
					return array( 0, false, 'Transport error' );
				}
				$code = (int) wp_remote_retrieve_response_code( $response );
			}
		}

		$success = $code >= 200 && $code < 300;
		if ( $success && 'sheets' === $endpoint['connector'] ) {
			$result = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( true !== ( $result['ok'] ?? null ) ) {
				return array( $code, false, 'Apps Script did not acknowledge the event' );
			}
		}

		return array( $code, $success, $success ? '' : 'Receiver returned an unsuccessful status' );
	}
}
