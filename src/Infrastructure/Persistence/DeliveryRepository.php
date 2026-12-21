<?php
/**
 * Delivery repository.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Application\Privacy\DataSubject;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * The durable outbox (ARCHITECTURE.md §11, §11.2; ADR-0016).
 *
 * - A delivery is written once per flow and event identity: `dedupe_hash` is unique, and a
 *   second write for the same hash changes nothing and returns the existing row.
 * - A queued delivery stores its frozen request encrypted under the context
 *   `delivery:<uuid>:request`, with a random idempotency key that stays the same on every
 *   attempt. Nothing is scheduled or sent here.
 * - A preparation failure is a terminal row with a stable error code and no request.
 * - A test send (D37) is a queued row marked `is_test`, with one attempt and a dedupe hash of
 *   its own, so it never satisfies live deduplication.
 * - A replay is a new queued row linked to its parent, with the parent's frozen request
 *   encrypted again under its own UUID. Its hash is the parent's UUID and the replay's
 *   sequence number, so two writers of the same sequence number write one row (ADR-0021 §4).
 * - Every write and read is checked: a failed query is `webhook_craft_database_error`.
 */
final class DeliveryRepository {

	public const REPLAY_PRESERVE = 'preserve';

	public const REPLAY_NEW = 'new';

	/**
	 * Most replays of one delivery.
	 */
	public const MAX_REPLAYS = 50;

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

		return $this->insert( self::values( $source ), $uuid, DeliveryRecord::QUEUED, $this->vault->encrypt( $request_json, self::request_context( $uuid ) ), $credential_id, $retry_mode, $max_attempts, $this->now(), null, null );
	}

	/**
	 * Queues a test send (D37): one attempt, never deduplicated against live deliveries.
	 *
	 * @param DeliverySource $source        Source, with a hash of the test's own.
	 * @param string         $request_json  Frozen request.
	 * @param int|null       $credential_id Credential, null without authentication.
	 * @param string         $retry_mode    Retry mode.
	 * @throws PersistenceException When a query fails.
	 */
	public function enqueue_test( DeliverySource $source, string $request_json, ?int $credential_id, string $retry_mode ): DeliveryRecord {
		$uuid   = wp_generate_uuid4();
		$values = self::values( $source );

		$values['is_test'] = 1;

		list( $record ) = $this->insert( $values, $uuid, DeliveryRecord::QUEUED, $this->vault->encrypt( $request_json, self::request_context( $uuid ) ), $credential_id, $retry_mode, 1, $this->now(), null, null );

		return $record;
	}

	/**
	 * Queues a replay of a delivery's frozen request, linked to it (ARCHITECTURE.md §11.3).
	 *
	 * @param DeliveryRecord $original     The delivery replayed.
	 * @param string         $request_json Its frozen request, decrypted.
	 * @param string         $mode         `preserve` keeps its idempotency key; `new` makes one.
	 * @param int            $sequence     This replay's number among the parent's replays.
	 * @param int|null       $session      When set, the connection that must write it (see insert()).
	 * @param string|null    $subject      The original's data subject identity, decrypted; the
	 *                                     replay carries it too, so erasure finds it (D68).
	 * @return array{DeliveryRecord, bool} The replay, and whether this call created it.
	 * @throws PersistenceException When a query fails or the mode is unknown.
	 */
	public function replay( DeliveryRecord $original, string $request_json, string $mode, int $sequence, ?int $session = null, ?string $subject = null ): array {
		if ( self::REPLAY_PRESERVE !== $mode && self::REPLAY_NEW !== $mode ) {
			throw new PersistenceException( 'webhook_craft_replay_mode_invalid' );
		}

		$uuid = wp_generate_uuid4();

		return $this->insert(
			array(
				'flow_id'         => $original->flow_id,
				'revision_id'     => $original->revision_id,
				'event_uuid'      => $original->event_uuid,
				'trigger_id'      => $original->trigger_id,
				'source_type'     => $original->source_type,
				'source_id'       => $original->source_id,
				'subject'         => $subject,
				'dedupe_hash'     => self::replay_hash( $original, $sequence ),
				'is_test'         => 0,
				'parent_id'       => $original->id,
				'replay_mode'     => $mode,
				'idempotency_key' => self::REPLAY_PRESERVE === $mode ? $original->idempotency_key : null,
			),
			$uuid,
			DeliveryRecord::QUEUED,
			$this->vault->encrypt( $request_json, self::request_context( $uuid ) ),
			$original->credential_id,
			$original->retry_mode,
			$original->max_attempts,
			$this->now(),
			null,
			null,
			$session
		);
	}

	/**
	 * Writes the next replay of a delivery when the administrator saw the current count, in one
	 * transaction holding a lock on the delivery replayed (ADR-0021, ADR-0027).
	 *
	 * - Two replays of one delivery, and a replay and the retention purge of its family, take
	 *   that lock in turn: the purge locks every member of a family before deleting it.
	 * - A delivery purged before the lock is taken is refused as not found; nothing is written.
	 * - The count is read after the lock is held, so a confirmation that saw an older count is
	 *   refused, and replay numbers are never written twice.
	 *
	 * @param DeliveryRecord $original     The delivery replayed.
	 * @param string         $request_json Its frozen request, decrypted.
	 * @param string         $mode         `preserve` or `new`.
	 * @param int            $expected     How many replays the administrator saw.
	 * @throws PersistenceException `webhook_craft_delivery_not_found` when it is gone,
	 *                              `webhook_craft_delivery_request_erased` when its request was
	 *                              erased, `webhook_craft_replay_limit`,
	 *                              `webhook_craft_replay_conflict`, or when a query or the commit
	 *                              fails.
	 * @throws \Throwable What a failed step threw, after the rollback.
	 */
	public function replay_confirmed( DeliveryRecord $original, string $request_json, string $mode, int $expected ): DeliveryRecord {
		$wpdb    = $this->wpdb;
		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			$locked = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, request_cipher IS NOT NULL AS has_request, data_subject_cipher FROM %i WHERE id = %d FOR UPDATE', $this->table(), $original->id ), ARRAY_A ) );
			if ( ! is_array( $locked ) ) {
				throw new PersistenceException( 'webhook_craft_delivery_not_found' );
			}
			// Erased since it was read (D68): the request read before the lock is never written.
			if ( '1' !== (string) $locked['has_request'] ) {
				throw new PersistenceException( 'webhook_craft_delivery_request_erased' );
			}
			$subject = is_string( $locked['data_subject_cipher'] ) && '' !== $locked['data_subject_cipher'] ? $this->vault->decrypt( $locked['data_subject_cipher'], self::subject_context( $original->uuid ) ) : null;

			$count = $this->replays( $original );
			if ( $count >= self::MAX_REPLAYS ) {
				throw new PersistenceException( 'webhook_craft_replay_limit' );
			}
			if ( $expected !== $count ) {
				// Replayed since the administrator looked.
				throw new PersistenceException( 'webhook_craft_replay_conflict' );
			}

			// Written only on the session that holds the lock: after a reconnect wpdb repeats
			// the statement on a new session, where the guard writes nothing (ADR-0015).
			list( $replay, $created ) = $this->replay( $original, $request_json, $mode, $count + 1, $session, $subject );
			if ( ! $created ) {
				throw new PersistenceException( 'webhook_craft_replay_conflict' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error || $this->session() !== $session ) {
			$wpdb->query( 'ROLLBACK' );

			throw new PersistenceException( 'webhook_craft_commit_uncertain' );
		}

		return $replay;
	}

	/**
	 * The connection ID.
	 *
	 * @throws PersistenceException When it cannot be read.
	 */
	private function session(): int {
		$wpdb    = $this->wpdb;
		$session = Database::count( $wpdb, $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
		if ( $session < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $session;
	}

	/**
	 * How many replays of a delivery are written: replay sequence numbers have no gaps, so this
	 * is the last number whose hash is written. Each check is a lookup on the unique hash index.
	 *
	 * @param DeliveryRecord $original Delivery.
	 * @return int From 0 to MAX_REPLAYS.
	 * @throws PersistenceException When a read fails.
	 */
	public function replays( DeliveryRecord $original ): int {
		$wpdb = $this->wpdb;
		for ( $sequence = 1; $sequence <= self::MAX_REPLAYS; $sequence++ ) {
			$found = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE dedupe_hash = %s', $this->table(), self::replay_hash( $original, $sequence ) ) ) );
			if ( null === $found ) {
				return $sequence - 1;
			}
		}

		return self::MAX_REPLAYS;
	}

	/**
	 * The deduplication hash of a delivery's replay.
	 *
	 * @param DeliveryRecord $original   Delivery.
	 * @param int            $sequence Replay number.
	 */
	private static function replay_hash( DeliveryRecord $original, int $sequence ): string {
		return hash( 'sha256', "webhook-craft-replay-v1\n" . $original->uuid . "\n" . $sequence );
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
		return $this->insert( self::values( $source ), wp_generate_uuid4(), DeliveryRecord::PREPARATION_FAILED, null, null, $retry_mode, $max_attempts, null, $error_code, $this->now() );
	}

	/**
	 * A delivery.
	 *
	 * @param int $id Delivery ID.
	 * @throws PersistenceException When the read fails.
	 */
	public function find( int $id ): ?DeliveryRecord {
		$wpdb = $this->wpdb;
		$row  = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, dedupe_hash, status, request_cipher IS NOT NULL AS has_request, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, terminal_at, is_test, parent_delivery_id, replay_mode FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A ) );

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
	 * Reveals a delivery's frozen request to a user (D38, ADR-0028): writes the audit record of
	 * who and when, never the content, and only then decrypts. Without the record nothing is
	 * revealed.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @param int            $user_id  The user it is revealed to.
	 * @throws PersistenceException `webhook_craft_delivery_request_erased` when it has no
	 *                              request, or when a query fails.
	 * @throws VaultException       When it cannot be decrypted.
	 */
	public function reveal( DeliveryRecord $delivery, int $user_id ): string {
		$wpdb   = $this->wpdb;
		$stored = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT request_cipher IS NOT NULL FROM %i WHERE id = %d', $this->table(), $delivery->id ) ) );
		if ( '1' !== (string) $stored ) {
			throw new PersistenceException( 'webhook_craft_delivery_request_erased' );
		}

		// Written only while the delivery still has its request, in one statement that reads
		// the row with a shared lock, so a retention purge or an erasure either runs first
		// (nothing is written) or waits and removes the record with the delivery (D74, F3).
		$audited = Database::rows( $wpdb, $wpdb->query( (string) $wpdb->prepare( 'INSERT INTO %i (delivery_id, user_id, revealed_at) SELECT id, %d, %s FROM %i WHERE id = %d AND request_cipher IS NOT NULL LOCK IN SHARE MODE', $wpdb->prefix . Schema::REVEALS, $user_id, $this->now(), $this->table(), $delivery->id ) ) );
		if ( 1 !== $audited ) {
			throw new PersistenceException( 'webhook_craft_delivery_request_erased' );
		}

		try {
			return $this->request( $delivery );
		} catch ( PersistenceException $e ) {
			// Erased between the check and the read.
			throw 'webhook_craft_request_not_found' === $e->getMessage() ? new PersistenceException( 'webhook_craft_delivery_request_erased' ) : $e;
		}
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
	 * Encryption context of a delivery's data subject identity.
	 *
	 * @param string $uuid Delivery UUID.
	 */
	public static function subject_context( string $uuid ): string {
		return 'delivery:' . $uuid . ':subject';
	}

	/**
	 * The row values of a delivery source.
	 *
	 * @param DeliverySource $source Source.
	 * @return array{flow_id: int, revision_id: int, event_uuid: string, trigger_id: string, source_type: string|null, source_id: int|null, subject: string|null, dedupe_hash: string, is_test: int, parent_id: int|null, replay_mode: string|null, idempotency_key: string|null}
	 */
	private static function values( DeliverySource $source ): array {
		return array(
			'flow_id'         => $source->revision->flow_id,
			'revision_id'     => $source->revision->id,
			'event_uuid'      => $source->event_uuid,
			'trigger_id'      => $source->trigger_id,
			'source_type'     => $source->source_type,
			'source_id'       => $source->source_id,
			'subject'         => $source->subject,
			'dedupe_hash'     => $source->dedupe_hash,
			'is_test'         => 0,
			'parent_id'       => null,
			'replay_mode'     => null,
			'idempotency_key' => null,
		);
	}

	/**
	 * Inserts a delivery once per hash.
	 *
	 * The insert leaves an existing row for the hash untouched (`ON DUPLICATE KEY UPDATE id =
	 * id`), so concurrent writers of the same event end with one row. WordPress connects without
	 * `CLIENT_FOUND_ROWS`, so one affected row is this call's insert: its record is built from
	 * the values written, and nothing more is read, so a committed delivery is never reported as
	 * failed (ADR-0021 §5). No affected row is a duplicate: the row holding the hash is read.
	 *
	 * @param array       $values          Source values; a null idempotency key gets a new one.
	 * @param string      $uuid            New delivery UUID.
	 * @param string      $status          Status.
	 * @param string|null $request_cipher  Encrypted request.
	 * @param int|null    $credential_id   Credential.
	 * @param string      $retry_mode      Retry mode.
	 * @param int         $max_attempts    Attempt limit.
	 * @param string|null $next_attempt_at Due time.
	 * @param string|null $error_code      Error code.
	 * @param string|null $terminal_at     Terminal time.
	 * @param int|null    $session         When set, the connection that must write the row: on
	 *                                     any other (a reconnect) nothing is written and it fails.
	 * @return array{DeliveryRecord, bool}
	 * @throws PersistenceException When a query fails or the existing row cannot be read.
	 * @throws VaultException       When a delivery's data subject cannot be encrypted.
	 * @phpstan-param array{flow_id: int, revision_id: int, event_uuid: string, trigger_id: string, source_type: string|null, source_id: int|null, subject: string|null, dedupe_hash: string, is_test: int, parent_id: int|null, replay_mode: string|null, idempotency_key: string|null} $values
	 */
	private function insert( array $values, string $uuid, string $status, ?string $request_cipher, ?int $credential_id, string $retry_mode, int $max_attempts, ?string $next_attempt_at, ?string $error_code, ?string $terminal_at, ?int $session = null ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}\z/', $values['dedupe_hash'] ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_dedupe_hash' );
		}

		$wpdb = $this->wpdb;
		$now  = $this->now();

		// Absent values are written as '' or 0 and stored as NULL: no real value is empty or
		// zero in these columns. The record below reads them back the same way.
		$source_type     = null === $values['source_type'] || '' === $values['source_type'] ? null : $values['source_type'];
		$source_id       = null === $values['source_id'] || 0 === $values['source_id'] ? null : $values['source_id'];
		$parent_id       = null === $values['parent_id'] || 0 === $values['parent_id'] ? null : $values['parent_id'];
		$replay_mode     = null === $values['replay_mode'] || '' === $values['replay_mode'] ? null : $values['replay_mode'];
		$credential_id   = 0 === $credential_id ? null : $credential_id;
		$request_cipher  = '' === $request_cipher ? null : $request_cipher;
		$next_attempt_at = '' === $next_attempt_at ? null : $next_attempt_at;
		$error_code      = '' === $error_code ? null : $error_code;
		$terminal_at     = '' === $terminal_at ? null : $terminal_at;
		$idempotency_key = $values['idempotency_key'] ?? bin2hex( random_bytes( 32 ) );

		// The data subject is stored only as a keyed hash, for lookups, and vault-encrypted, so a
		// key rotation can re-hash it (D68). A failure record written because the vault is not
		// ready keeps no subject and, so that nothing identifying stays unerasable, no source.
		$subject_ref    = null;
		$subject_cipher = null;
		if ( null !== $values['subject'] && ! DataSubject::is_identity( $values['subject'] ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_subject' );
		}
		if ( null !== $values['subject'] ) {
			try {
				$subject_ref    = $this->vault->subject_ref( $values['subject'] );
				$subject_cipher = $this->vault->encrypt( $values['subject'], self::subject_context( $uuid ) );
			} catch ( VaultException $e ) {
				if ( DeliveryRecord::PREPARATION_FAILED !== $status ) {
					throw $e;
				}
				$subject_ref    = null;
				$subject_cipher = null;
				$source_type    = null;
				$source_id      = null;
			}
		}

		$inserted = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					"INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, data_subject_ref, data_subject_cipher, is_test, dedupe_hash, parent_delivery_id, replay_mode, status, request_cipher, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, updated_at, terminal_at) SELECT %s, %d, %d, %s, %s, NULLIF(%s, ''), NULLIF(%d, 0), NULLIF(%s, ''), NULLIF(%s, ''), %d, %s, NULLIF(%d, 0), NULLIF(%s, ''), %s, NULLIF(%s, ''), NULLIF(%d, 0), %s, %s, 0, %d, NULLIF(%s, ''), NULLIF(%s, ''), %s, %s, NULLIF(%s, '') FROM DUAL WHERE ( 0 = %d OR CONNECTION_ID() = %d ) ON DUPLICATE KEY UPDATE id = id",
					$this->table(),
					$uuid,
					$values['flow_id'],
					$values['revision_id'],
					$values['event_uuid'],
					$values['trigger_id'],
					(string) $source_type,
					(int) $source_id,
					(string) $subject_ref,
					(string) $subject_cipher,
					$values['is_test'],
					$values['dedupe_hash'],
					(int) $parent_id,
					(string) $replay_mode,
					$status,
					(string) $request_cipher,
					(int) $credential_id,
					$idempotency_key,
					$retry_mode,
					$max_attempts,
					(string) $next_attempt_at,
					(string) $error_code,
					$now,
					$now,
					(string) $terminal_at,
					(int) $session,
					(int) $session
				)
			)
		);

		if ( 1 === $inserted && $wpdb->insert_id > 0 ) {
			$record = new DeliveryRecord(
				(int) $wpdb->insert_id,
				$uuid,
				$values['flow_id'],
				$values['revision_id'],
				$values['event_uuid'],
				$values['trigger_id'],
				$source_type,
				$source_id,
				$values['dedupe_hash'],
				$status,
				null !== $request_cipher,
				$credential_id,
				$idempotency_key,
				$retry_mode,
				0,
				$max_attempts,
				$next_attempt_at,
				$error_code,
				$now,
				$terminal_at,
				1 === $values['is_test'],
				$parent_id,
				$replay_mode
			);

			return array( $record, true );
		}

		if ( null !== $session && $this->session() !== $session ) {
			// The connection was replaced: the guarded insert wrote nothing, and the lock the
			// caller holds is gone with the old session.
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$row = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT id, uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, dedupe_hash, status, request_cipher IS NOT NULL AS has_request, credential_id, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, last_error_code, created_at, terminal_at, is_test, parent_delivery_id, replay_mode FROM %i WHERE dedupe_hash = %s', $this->table(), $values['dedupe_hash'] ), ARRAY_A ) );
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
			null === $row['terminal_at'] ? null : (string) $row['terminal_at'],
			'1' === (string) $row['is_test'],
			null === $row['parent_delivery_id'] ? null : (int) $row['parent_delivery_id'],
			null === $row['replay_mode'] ? null : (string) $row['replay_mode']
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
