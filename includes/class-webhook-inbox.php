<?php

declare(strict_types=1);

namespace Raims\WooCommerce;

final class WebhookInbox {

	private const SCAN = 'raims_wc_scan_webhooks';
	private const PROCESS = 'raims_wc_process_webhook';
	private const SCHEMA = 'raims_wc_webhook_schema';
	private const VERSION = 1;

	public static function register(): void {
		add_action( 'init', array( self::class, 'install' ) );
		add_action( 'action_scheduler_init', array( self::class, 'ensureScheduled' ) );
		add_action( 'action_scheduler_ensure_recurring_actions', array( self::class, 'ensureScheduled' ) );
		add_action( self::SCAN, array( self::class, 'scan' ) );
		add_action( self::PROCESS, array( self::class, 'process' ), 10, 2 );
		if ( did_action( 'action_scheduler_init' ) ) {
			self::ensureScheduled();
		}
	}

	public static function install(): void {
		global $wpdb;
		if ( self::VERSION === (int) get_option( self::SCHEMA ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$collation = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			environment varchar(10) NOT NULL,
			event_id char(36) NOT NULL,
			payload text NOT NULL,
			state varchar(10) NOT NULL,
			attempts int unsigned NOT NULL DEFAULT 0,
			available_at bigint unsigned NOT NULL,
			received_at bigint unsigned NOT NULL,
			PRIMARY KEY  (environment,event_id),
			KEY due (state,available_at),
			KEY retention (state,received_at)
		) $collation;" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm that dbDelta created the table before marking the schema installed.
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			update_option( self::SCHEMA, self::VERSION, false );
		}
	}

	public static function ensureScheduled(): void {
		if ( ! as_has_scheduled_action( self::SCAN, array(), Reconciliation::GROUP ) ) {
			as_schedule_recurring_action( time(), MINUTE_IN_SECONDS, self::SCAN, array(), Reconciliation::GROUP, true );
		}
	}

	public static function accept( string $environment, string $id, array $event ): bool {
		global $wpdb;
		$payload = wp_json_encode( $event );
		if ( self::VERSION !== (int) get_option( self::SCHEMA ) || ! is_string( $payload ) ) {
			return false;
		}
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Persist or deduplicate the event atomically.
		return false !== $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (environment,event_id,payload,state,available_at,received_at)
			VALUES (%s,%s,%s,'pending',%d,%d)
			ON DUPLICATE KEY UPDATE
				available_at=IF(state='failed',%d,available_at),
				received_at=IF(state='failed',%d,received_at),
				attempts=IF(state='failed',0,attempts),
				state=IF(state='failed','pending',state)",
			self::table(), $environment, $id, $payload, $now, $now, $now, $now
		) );
	}

	public static function failedCount( string $environment ): int {
		global $wpdb;
		if ( self::VERSION !== (int) get_option( self::SCHEMA ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Workers change the count concurrently.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE environment=%s AND state='failed'", self::table(), $environment ) );
	}

	public static function requeueFailed( string $environment ): ?int {
		global $wpdb;
		if ( self::VERSION !== (int) get_option( self::SCHEMA ) ) {
			return null;
		}
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reserve the retry batch and update its state in one statement.
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET state='pending',attempts=0,available_at=%d,received_at=%d
			WHERE environment=%s AND state='failed' ORDER BY received_at,event_id LIMIT 50",
			self::table(), $now, $now, $environment
		) );
		return false === $updated ? null : $updated;
	}

	public static function scan(): void {
		global $wpdb;
		if ( self::VERSION !== (int) get_option( self::SCHEMA ) ) {
			return;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Search the current queue state across workers.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT environment,event_id FROM %i WHERE state='pending' AND available_at<=%d ORDER BY available_at LIMIT 20",
			$table, time()
		), ARRAY_A );
		foreach ( $rows ?? array() as $row ) {
			as_enqueue_async_action( self::PROCESS, array( $row['environment'], $row['event_id'] ), Reconciliation::GROUP, true );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prune terminal events in a bounded batch.
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM %i WHERE state IN ('done','failed') AND received_at<%d LIMIT 100",
			$table, time() - 30 * DAY_IN_SECONDS
		) );
	}

	public static function process( string $environment, string $id ): void {
		global $wpdb;
		$table = self::table();
		$now = time();
		// The lease makes abandoned jobs eligible again, including after a PHP process stops.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim a due event without racing another worker.
		$claimed = $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET available_at=%d,attempts=attempts+1
			WHERE environment=%s AND event_id=%s AND state='pending' AND available_at<=%d",
			$table, $now + 5 * MINUTE_IN_SECONDS, $environment, $id, $now
		) );
		if ( 1 !== $claimed ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the attempt number from the current lease.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT payload,attempts,received_at FROM %i WHERE environment=%s AND event_id=%s",
			$table, $environment, $id
		), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return;
		}
		$state = 'done';
		$available = $now;
		try {
			Webhook::process( $environment, $id, json_decode( $row['payload'], true, 16, JSON_THROW_ON_ERROR ) );
		} catch ( \Throwable $error ) {
			$state = $now >= (int) $row['received_at'] + 3 * DAY_IN_SECONDS ? 'failed' : 'pending';
			$available = $now + min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( 6, (int) $row['attempts'] ) ) );
			wc_get_logger()->warning( 'failed' === $state ? 'webhook_processing_exhausted' : 'webhook_processing_retry', array(
				'source' => Reconciliation::GROUP, 'event_id' => $id, 'environment' => $environment,
				'http_status' => $error instanceof ApiFailure ? $error->httpStatus : null,
				'api_code' => $error instanceof ApiFailure ? $error->apiCode : null,
			) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the worker with the matching lease can finish the attempt.
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i SET state=%s,available_at=%d,payload=CASE WHEN %s='done' THEN '' ELSE payload END
			WHERE environment=%s AND event_id=%s AND state='pending' AND received_at=%d AND attempts=%d",
			$table, $state, $available, $state, $environment, $id, $row['received_at'], $row['attempts']
		) );
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raims_wc_webhook_inbox';
	}
}
