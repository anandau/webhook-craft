<?php
/**
 * Delivery repository.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * The durable outbox (ARCHITECTURE.md §11, §11.2; ADR-0016).
 *
 * - A delivery is written once per flow and event identity: `dedupe_hash` is unique, and a
 *   second write for the same hash changes nothing and returns the existing row.
 * - A queued delivery stores its frozen request encrypted under the context
 *   `delivery:<uuid>:request`, with a random idempotency key that stays the same on every
 *   attempt. Nothing is scheduled or sent here.
 * - A preparation failure is a terminal row with a stable error code and no request.
 * - Every write and read is checked: a failed query is `webhook_craft_database_error`.
 */
final class DeliveryRepository {

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb  Database.
	 * @param Vault          $vault Vault.
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly Vault $vault,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Queues a delivery with its frozen request, unless one exists for the same hash.
	 *
	 * @param DeliverySource $source        Source.
	 * @param string         $request_json  Frozen request.
	 * @param int|null       $credential_id Credential, null without authentication.
	 * @param string         $retry_mode    Retry mode.
	 * @param int            $max_attempts  Attempt limit.
	 * @return array{DeliveryRecord, bool} The delivery, and whether this call created it.
	 * @throws PersistenceException When a query fails.
	 */
	public function enqueue( DeliverySource $source, string $request_json, ?int $credential_id, string $retry_mode, int $max_attempts ): array {
		$uuid = wp_generate_uuid4();

		return $this->insert( $source, $uuid, DeliveryRecord::QUEUED, $this->vault->encrypt( $request_json, self::request_context( $uuid ) ), $credential_id, $retry_mode, $max_attempts, $this->now(), null, null );
	}

	/**
	 * Records that a delivery could not be prepared, unless one exists for the same hash.
	 *
	 * @param DeliverySource $source       Source.
	 * @param string         $error_code   Stable error code.
	 * @param string         $retry_mode   Retry mode.
	 * @param int            $max_attempts Attempt limit.
	 * @return array{DeliveryRecord, bool} The delivery, and whether this call created it.
	 * @throws PersistenceException When a query fails.
	 */
	public function record_preparation_failure( DeliverySource $source, string $error_code, string $retry_mode, int $max_attempts ): array {
		return $this->insert( $source, wp_generate_uuid4(), DeliveryRecord::PREPARATION_FAILED, null, null, $retry_mode, $max_attempts, null, $error_code, $this->now() );
	}

	/**
	 * A delivery.
	 *
	 * @param int $id Delivery ID.
	 * @throws PersistenceException When the read fails.
	 */
	public function find( int $id ): ?DeliveryRecord {
		$wpdb = $this->wpdb;
		$row  = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, dedupe_hash, status, request_cipher IS NOT NULL AS has_request, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, terminal_at FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A ) );

		return is_array( $row ) ? self::record( $row ) : null;
	}

	/**
	 * The decrypted frozen request of a queued delivery.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @throws PersistenceException When it has none or the read fails.
	 */
	public function request( DeliveryRecord $delivery ): string {
		$wpdb   = $this->wpdb;
		$cipher = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT request_cipher FROM %i WHERE id = %d', $this->table(), $delivery->id ) ) );
		if ( ! is_string( $cipher ) || '' === $cipher ) {
			throw new PersistenceException( 'webhook_craft_request_not_found' );
		}

		return $this->vault->decrypt( $cipher, self::request_context( $delivery->uuid ) );
	}

	/**
	 * Encryption context of a delivery's frozen request.
	 *
	 * @param string $uuid Delivery UUID.
	 */
	public static function request_context( string $uuid ): string {
		return 'delivery:' . $uuid . ':request';
	}

	/**
	 * Inserts a delivery once per hash, then reads the row that holds the hash.
	 *
	 * The insert leaves an existing row for the hash untouched (`ON DUPLICATE KEY UPDATE id =
	 * id`), so concurrent writers of the same event end with one row. The row read back is
	 * this call's when its UUID is the one just written.
	 *
	 * @param DeliverySource $source          Source.
	 * @param string         $uuid            New delivery UUID.
	 * @param string         $status          Status.
	 * @param string|null    $request_cipher  Encrypted request.
	 * @param int|null       $credential_id   Credential.
	 * @param string         $retry_mode      Retry mode.
	 * @param int            $max_attempts    Attempt limit.
	 * @param string|null    $next_attempt_at Due time.
	 * @param string|null    $error_code      Error code.
	 * @param string|null    $terminal_at     Terminal time.
	 * @return array{DeliveryRecord, bool}
	 * @throws PersistenceException When a query fails or the row cannot be read back.
	 */
	private function insert( DeliverySource $source, string $uuid, string $status, ?string $request_cipher, ?int $credential_id, string $retry_mode, int $max_attempts, ?string $next_attempt_at, ?string $error_code, ?string $terminal_at ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}\z/', $source->dedupe_hash ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_dedupe_hash' );
		}

		$wpdb = $this->wpdb;
		$now  = $this->now();

		Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					// Absent values are written as '' or 0 and stored as NULL: no real value is empty
					// or zero in these columns.
					"INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, is_test, dedupe_hash, status, request_cipher, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, updated_at, terminal_at) VALUES (%s, %d, %d, %s, %s, NULLIF(%s, ''), NULLIF(%d, 0), 0, %s, %s, NULLIF(%s, ''), NULLIF(%d, 0), %s, %s, 0, %d, NULLIF(%s, ''), NULLIF(%s, ''), %s, %s, NULLIF(%s, '')) ON DUPLICATE KEY UPDATE id = id",
					$this->table(),
					$uuid,
					$source->revision->flow_id,
					$source->revision->id,
					$source->event_uuid,
					$source->trigger_id,
					(string) $source->source_type,
					(int) $source->source_id,
					$source->dedupe_hash,
					$status,
					(string) $request_cipher,
					(int) $credential_id,
					bin2hex( random_bytes( 32 ) ),
					$retry_mode,
					$max_attempts,
					(string) $next_attempt_at,
					(string) $error_code,
					$now,
					$now,
					(string) $terminal_at
				)
			)
		);

		$row = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, dedupe_hash, status, request_cipher IS NOT NULL AS has_request, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, terminal_at FROM %i WHERE dedupe_hash = %s', $this->table(), $source->dedupe_hash ), ARRAY_A ) );
		if ( ! is_array( $row ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$record = self::record( $row );

		return array( $record, $record->uuid === $uuid );
	}

	/**
	 * A record from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function record( array $row ): DeliveryRecord {
		return new DeliveryRecord(
			(int) $row['id'],
			(string) $row['uuid'],
			(int) $row['flow_id'],
			(int) $row['revision_id'],
			(string) $row['event_uuid'],
			(string) $row['trigger_id'],
			null === $row['source_type'] ? null : (string) $row['source_type'],
			null === $row['source_id'] ? null : (int) $row['source_id'],
			(string) $row['dedupe_hash'],
			(string) $row['status'],
			'1' === (string) $row['has_request'],
			null === $row['credential_id'] ? null : (int) $row['credential_id'],
			(string) $row['idempotency_key'],
			(string) $row['retry_mode'],
			(int) $row['attempt_count'],
			(int) $row['max_attempts'],
			null === $row['next_attempt_at'] ? null : (string) $row['next_attempt_at'],
			null === $row['last_error_code'] ? null : (string) $row['last_error_code'],
			(string) $row['created_at'],
			null === $row['terminal_at'] ? null : (string) $row['terminal_at']
		);
	}

	/**
	 * The full table name.
	 */
	private function table(): string {
		return $this->wpdb->prefix . Schema::DELIVERIES;
	}

	/**
	 * Current UTC time as a DATETIME string.
	 */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
