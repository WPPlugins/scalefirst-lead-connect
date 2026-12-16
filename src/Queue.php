<?php

namespace ScaleFirst\LeadConnect;

final class Queue {
	public const HOOK = 'sflc_process_queue';

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sflc_deliveries';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			job_key char(64) NOT NULL,
			provider varchar(32) NOT NULL,
			form_id varchar(100) NOT NULL,
			config_version varchar(36) NOT NULL,
			status varchar(20) NOT NULL,
			payload mediumtext NULL,
			created_at datetime NOT NULL,
			claimed_at datetime NULL,
			http_code smallint unsigned NOT NULL DEFAULT 0,
			error_code varchar(40) NOT NULL DEFAULT '',
			duration_ms int unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY job_key (job_key),
			KEY status_created (status,created_at),
			KEY created_at (created_at)
		) $charset;"
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the custom table exists after dbDelta().
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			update_option( 'sflc_schema', '1', false );
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'sflc_minute', self::HOOK );
		}
	}

	public function enqueue( string $key, array $config, array $payload, string $error = '' ): void {
		global $wpdb;
		$json = wp_json_encode( $payload );
		if ( false === $json ) {
			$error = 'payload_encoding';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The custom queue uses one atomic insert to enforce job uniqueness.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (job_key, provider, form_id, config_version, status, payload, created_at, error_code)
				VALUES (%s, %s, %s, %s, %s, NULLIF(%s, ''), UTC_TIMESTAMP(), %s)
				ON DUPLICATE KEY UPDATE id = id",
				self::table(),
				$key,
				$config['provider'],
				$config['form'],
				$config['version'],
				$error ? 'failed' : 'pending',
				$error ? '' : $json,
				$error
			)
		);
	}

	public function discard_pending(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear pending payloads from the custom queue in one update.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'failed', payload = NULL, error_code = 'integration_disabled' WHERE status = 'pending'",
				self::table()
			)
		);
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claims and retention updates on the custom table must use current database state across workers.
	public function work( Salesforce $salesforce ): void {
		global $wpdb;
		$table = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'failed', payload = NULL, error_code = 'expired' WHERE status = 'pending' AND created_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR",
				$table
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'uncertain', payload = NULL, error_code = 'worker_interrupted' WHERE status = 'processing' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE",
				$table
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY LIMIT 1000',
				$table
			)
		);
		$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'pending' ORDER BY created_at, id LIMIT 10", $table ) );
		$deadline = microtime( true ) + 18;
		foreach ( $ids as $id ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'processing', claimed_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'pending' AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR",
					$table,
					$id
				)
			);
			if ( 1 !== $claimed ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT config_version, payload FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
			if ( ! $row ) {
				continue;
			}
			// Erase the payload before attempting delivery. A crashed worker never replays.
			if ( 1 !== $wpdb->update(
				$table,
				array( 'payload' => null ),
				array(
					'id'     => $id,
					'status' => 'processing',
				)
			) ) {
				continue;
			}
			wp_cache_delete( 'sflc_integration', 'options' );
			$config = get_option( 'sflc_integration', array() );
			$result = array(
				'status'     => 'failed',
				'error_code' => 'configuration_changed',
			);
			if ( ! empty( $config['active'] ) && $row['config_version'] === $config['version'] ) {
				try {
					$result = $salesforce->send( $config, json_decode( $row['payload'], true, 32, JSON_THROW_ON_ERROR ) );
				} catch ( \InvalidArgumentException | \JsonException | \TypeError $error ) {
					$result = array(
						'status'     => 'failed',
						'error_code' => 'invalid_payload',
					);
				}
			}
			$wpdb->update(
				$table,
				$result,
				array(
					'id'     => $id,
					'status' => 'processing',
				)
			);
		}
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The dashboard reports live counts from the custom queue.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', self::table() ), OBJECT_K ) ?: array();
	}

	public function recent(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fetch the current 50 most recent rows from the custom delivery table.
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT created_at, provider, form_id, config_version, status, http_code, error_code, duration_ms FROM %i ORDER BY id DESC LIMIT 50',
				self::table()
			),
			ARRAY_A
		) ?: array();
	}

	public static function remove(): void {
		global $wpdb;
		wp_clear_scheduled_hook( self::HOOK );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes only this plugin's custom table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
		delete_option( 'sflc_schema' );
		delete_option( 'sflc_integration' );
	}
}
