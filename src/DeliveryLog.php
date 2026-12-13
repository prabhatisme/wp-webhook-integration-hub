<?php
/**
 * Durable delivery state and atomic worker claims.
 *
 * @package WebhookHub
 */

namespace WebhookHub;

// Custom queue table queries intentionally bypass object caching and post APIs.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

final class DeliveryLog {
	public function __construct( private \wpdb $db ) {}

	private function table(): string {
		return $this->db->prefix . 'wh_delivery_logs';
	}

	public function install(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->table();
		$collate = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				endpoint_id char(36) NOT NULL,
				destination char(36) NOT NULL,
				event_id char(36) NOT NULL,
				payload text NOT NULL,
				status varchar(12) NOT NULL,
				attempts tinyint unsigned NOT NULL DEFAULT 0,
				available_at bigint unsigned NOT NULL,
				updated_at bigint unsigned NOT NULL,
				claim char(36) NOT NULL DEFAULT '',
				http_code smallint unsigned NOT NULL DEFAULT 0,
				latency_ms int unsigned NOT NULL DEFAULT 0,
				detail varchar(80) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY event_endpoint (endpoint_id,event_id),
				KEY due (status,available_at,id),
				KEY retention (status,updated_at,id)
			) $collate;"
		);

		return $table === $this->db->get_var(
			$this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) )
		);
	}

	public function enqueue( string $id, string $destination, array $event ): int {
		$payload = wp_json_encode( $event );
		if ( false === $payload ) {
			return 0;
		}

		$now = time();
		$inserted = $this->db->query(
			$this->db->prepare(
				"INSERT INTO %i (endpoint_id, destination, event_id, payload, status, available_at, updated_at)
				VALUES (%s, %s, %s, %s, 'queued', %d, %d)
				ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
				$this->table(),
				$id,
				$destination,
				$event['id'],
				$payload,
				$now,
				$now
			)
		);

		return false !== $inserted ? (int) $this->db->insert_id : 0;
	}

	public function due( int $now ): array {
		return $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM %i WHERE status IN ('queued','running') AND available_at <= %d ORDER BY available_at, id LIMIT 20",
				$this->table(),
				$now
			),
			ARRAY_A
		) ?? array();
	}

	public function claim( array $row, string $token, int $now ): bool {
		return 1 === $this->db->query(
			$this->db->prepare(
				"UPDATE %i SET status = 'running', claim = %s, attempts = attempts + 1,
				available_at = %d, updated_at = %d WHERE id = %d AND claim = %s
				AND attempts = %d AND status IN ('queued','running') AND available_at <= %d",
				$this->table(),
				$token,
				$now + 120,
				$now,
				$row['id'],
				$row['claim'],
				$row['attempts'],
				$now
			)
		);
	}

	public function finish( int $id, string $token, string $status, int $available, int $code, int $latency, string $detail ): void {
		$this->db->update(
			$this->table(),
			array(
				'status'       => $status,
				'available_at' => $available,
				'updated_at'   => time(),
				'http_code'    => $code,
				'latency_ms'   => $latency,
				'detail'       => $detail,
			),
			array(
				'id' => $id,
				'claim' => $token,
				'status' => 'running',
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s' ),
			array( '%d', '%s', '%s' )
		);
	}

	public function recent( int $offset ): array {
		return $this->db->get_results(
			$this->db->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 26 OFFSET %d', $this->table(), $offset ),
			ARRAY_A
		) ?? array();
	}

	public function failed( int $limit ): array {
		return $this->db->get_col(
			$this->db->prepare( "SELECT id FROM %i WHERE status = 'failed' ORDER BY updated_at, id LIMIT %d", $this->table(), $limit )
		);
	}

	public function replay( int $id ): bool {
		return 1 === $this->db->update(
			$this->table(),
			array(
				'status'       => 'queued',
				'attempts'     => 0,
				'claim'        => '',
				'available_at' => time(),
				'updated_at'   => time(),
				'http_code'    => 0,
				'latency_ms'   => 0,
				'detail'       => '',
			),
			array(
				'id' => $id,
				'status' => 'failed',
			),
			array( '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s' ),
			array( '%d', '%s' )
		);
	}

	public function counts(): ?array {
		$counts = $this->db->get_results(
			$this->db->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $this->table() ),
			OBJECT_K
		);
		return '' === $this->db->last_error ? $counts : null;
	}

	public function prune( int $now ): void {
		$this->db->query(
			$this->db->prepare(
				"DELETE FROM %i WHERE status IN ('delivered','failed') AND updated_at < %d LIMIT 200",
				$this->table(),
				$now - 30 * DAY_IN_SECONDS
			)
		);
	}
}
