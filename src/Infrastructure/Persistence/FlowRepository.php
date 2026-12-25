<?php
/**
 * Flow repository.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * Flows and their immutable published revisions (ARCHITECTURE.md §11; ADR-0015).
 *
 * - Every change is guarded by the flow's `lock_version`: a write names the version it
 *   read, and a stale version is `webhook_craft_flow_conflict` with nothing written.
 * - Drafts and definitions are encrypted with context binding: `flow:<uuid>:draft` and
 *   `flow:<uuid>:revision:<n>`. A definition's SHA-256 checksum of its canonical JSON is
 *   checked on every load (`webhook_craft_revision_corrupt`). The checksum is never exposed.
 * - Revisions are insert-only. Publishing bumps the lock, allocates the next number, inserts
 *   the revision and points the flow at it, in one transaction. Every step is checked: a
 *   failed start writes nothing, a failed step rolls back, and a failed COMMIT is
 *   `webhook_craft_commit_uncertain`, because the outcome is then unknown and the caller
 *   must read the flow again before retrying. Every write in the transaction is guarded on
 *   the database session that began it, so a statement wpdb replays after reconnecting
 *   cannot autocommit on a new session.
 * - A failed query is `webhook_craft_database_error`, never "not found" or a stale lock.
 * - Deleting is soft: the flow is disabled and hidden, its revisions stay for history.
 * - Validation of definitions belongs to the caller (`FlowLifecycle`); this class stores
 *   what it is given.
 */
final class FlowRepository {

	/**
	 * Most flows read in one page by {@see self::active_for_trigger()}. Dispatch reads every
	 * page, so the bound limits memory, never which flows run.
	 */
	public const FLOW_PAGE_SIZE = 200;

	/**
	 * Most flows or revisions in one listed page (ARCHITECTURE.md §13).
	 */
	public const MAX_PAGE_SIZE = 100;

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
	 * Creates a disabled flow with no draft and no revision.
	 *
	 * @param string $name    Name.
	 * @param int    $user_id Acting user.
	 * @throws PersistenceException When the name is invalid or the insert fails.
	 */
	public function create( string $name, int $user_id ): FlowRecord {
		$wpdb = $this->wpdb;
		$now  = $this->now();
		$uuid = wp_generate_uuid4();
		$name = RecordName::normalize( $name );

		$inserted = $wpdb->insert(
			$this->table( Schema::FLOWS ),
			array(
				'uuid'       => $uuid,
				'name'       => $name,
				'enabled'    => 0,
				'created_by' => $user_id,
				'updated_by' => $user_id,
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);

		if ( 1 !== Database::rows( $wpdb, $inserted ) || $wpdb->insert_id < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		// Built from the written values: a read after the insert could fail although the flow
		// exists (ADR-0019).
		return new FlowRecord( (int) $wpdb->insert_id, $uuid, $name, false, null, false, 0, $now, $now, null );
	}

	/**
	 * Creates a disabled flow whose draft is the given definition, in one insert: a copy of
	 * another flow. It has no revision, so it sends nothing until it is published and enabled.
	 *
	 * @param string $name       Name.
	 * @param string $draft_json Draft JSON, already checked by the caller.
	 * @param int    $user_id    Acting user.
	 * @throws PersistenceException When the name is invalid or the insert fails.
	 */
	public function create_with_draft( string $name, string $draft_json, int $user_id ): FlowRecord {
		$wpdb = $this->wpdb;
		$now  = $this->now();
		$uuid = wp_generate_uuid4();
		$name = RecordName::normalize( $name );
		$flow = new FlowRecord( 0, $uuid, $name, false, null, true, 0, $now, $now, null );

		$inserted = $wpdb->insert(
			$this->table( Schema::FLOWS ),
			array(
				'uuid'         => $uuid,
				'name'         => $name,
				'enabled'      => 0,
				'draft_cipher' => $this->vault->encrypt( $draft_json, self::draft_context( $flow ) ),
				'created_by'   => $user_id,
				'updated_by'   => $user_id,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s' )
		);

		if ( 1 !== Database::rows( $wpdb, $inserted ) || $wpdb->insert_id < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return new FlowRecord( (int) $wpdb->insert_id, $uuid, $name, false, null, true, 0, $now, $now, null );
	}

	/**
	 * A flow that is not deleted.
	 *
	 * @param int $id Flow ID.
	 * @throws PersistenceException When the read fails.
	 */
	public function find( int $id ): ?FlowRecord {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, uuid, name, enabled, active_revision_id, draft_cipher IS NOT NULL AS has_draft, lock_version, created_at, updated_at, deleted_at FROM %i WHERE id = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$id
				),
				ARRAY_A
			)
		);

		return is_array( $row ) ? self::flow( $row ) : null;
	}

	/**
	 * Views of the flows list besides all flows. A flow is `failing` when it is enabled and
	 * its most recent live delivery ended without getting through (failed, unknown, blocked or
	 * preparation failed; waiting, sending and cancelled deliveries are not failing); it has `unpublished` edits when
	 * it is published and has a saved draft (drafts equal to the published revision are
	 * not kept, see {@see self::save_draft()} and {@see self::publish()}).
	 */
	public const VIEWS = array( 'enabled', 'disabled', 'failing', 'unpublished' );

	/**
	 * A page of flows (newest change first, or by name) with each one's active revision.
	 *
	 * @param string      $search     Name contains this; '' for any.
	 * @param bool|null   $enabled    Enabled state; null for any.
	 * @param string|null $trigger_id Trigger of the active revision; null for any.
	 * @param string      $order      `updated` (newest first) or `name` (A to Z).
	 * @param int         $page       Page, from 1.
	 * @param int         $per_page   Flows per page, 1 to 100.
	 * @param string|null $view       One of {@see self::VIEWS}; null for all flows.
	 * @return array{0: list<array{0: FlowRecord, 1: RevisionRecord|null}>, 1: int}
	 * @throws PersistenceException When the arguments are out of range or a read fails.
	 */
	public function page( string $search, ?bool $enabled, ?string $trigger_id, string $order, int $page, int $per_page, ?string $view = null ): array {
		if ( $page < 1 || $per_page < 1 || $per_page > self::MAX_PAGE_SIZE || ! in_array( $order, array( 'updated', 'name' ), true ) || ( null !== $view && ! in_array( $view, self::VIEWS, true ) ) ) {
			throw new PersistenceException( 'webhook_craft_invalid_page' );
		}

		$wpdb       = $this->wpdb;
		$like       = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		$state      = null === $enabled ? -1 : ( $enabled ? 1 : 0 );
		$trigger    = $trigger_id ?? '';
		$flows      = $this->table( Schema::FLOWS );
		$revisions  = $this->table( Schema::REVISIONS );
		$deliveries = $this->table( Schema::DELIVERIES );
		$offset     = ( $page - 1 ) * $per_page;
		$view       = $view ?? '';

		// The view is one more guarded condition, like the others: `failing` reads each enabled
		// flow's newest live delivery on the (flow_id, created_at, id) index.
		$total = Database::count(
			$wpdb,
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i f LEFT JOIN %i r ON r.id = f.active_revision_id AND r.flow_id = f.id WHERE f.deleted_at IS NULL AND ( %s = '' OR f.name LIKE %s ) AND ( %d = -1 OR f.enabled = %d ) AND ( %s = '' OR r.trigger_id = %s ) AND ( %s = '' OR ( %s = 'enabled' AND f.enabled = 1 ) OR ( %s = 'disabled' AND f.enabled = 0 ) OR ( %s = 'unpublished' AND f.active_revision_id IS NOT NULL AND f.draft_cipher IS NOT NULL ) OR ( %s = 'failing' AND f.enabled = 1 AND ( SELECT d.status FROM %i d WHERE d.flow_id = f.id AND d.is_test = 0 ORDER BY d.created_at DESC, d.id DESC LIMIT 1 ) IN ( %s, %s, %s, %s ) ) )",
					$flows,
					$revisions,
					$like,
					$like,
					$state,
					$state,
					$trigger,
					$trigger,
					$view,
					$view,
					$view,
					$view,
					$view,
					$deliveries,
					DeliveryRecord::FAILED,
					DeliveryRecord::UNKNOWN,
					DeliveryRecord::BLOCKED,
					DeliveryRecord::PREPARATION_FAILED
				)
			)
		);

		if ( 'name' === $order ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT f.id, f.uuid, f.name, f.enabled, f.active_revision_id, f.draft_cipher IS NOT NULL AS has_draft, f.lock_version, f.created_at, f.updated_at, f.deleted_at, r.id AS revision_id, r.revision_no, r.trigger_id, r.schema_version, r.created_at AS revision_created_at FROM %i f LEFT JOIN %i r ON r.id = f.active_revision_id AND r.flow_id = f.id WHERE f.deleted_at IS NULL AND ( %s = '' OR f.name LIKE %s ) AND ( %d = -1 OR f.enabled = %d ) AND ( %s = '' OR r.trigger_id = %s ) AND ( %s = '' OR ( %s = 'enabled' AND f.enabled = 1 ) OR ( %s = 'disabled' AND f.enabled = 0 ) OR ( %s = 'unpublished' AND f.active_revision_id IS NOT NULL AND f.draft_cipher IS NOT NULL ) OR ( %s = 'failing' AND f.enabled = 1 AND ( SELECT d.status FROM %i d WHERE d.flow_id = f.id AND d.is_test = 0 ORDER BY d.created_at DESC, d.id DESC LIMIT 1 ) IN ( %s, %s, %s, %s ) ) ) ORDER BY f.name ASC, f.id ASC LIMIT %d OFFSET %d",
					$flows,
					$revisions,
					$like,
					$like,
					$state,
					$state,
					$trigger,
					$trigger,
					$view,
					$view,
					$view,
					$view,
					$view,
					$deliveries,
					DeliveryRecord::FAILED,
					DeliveryRecord::UNKNOWN,
					DeliveryRecord::BLOCKED,
					DeliveryRecord::PREPARATION_FAILED,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT f.id, f.uuid, f.name, f.enabled, f.active_revision_id, f.draft_cipher IS NOT NULL AS has_draft, f.lock_version, f.created_at, f.updated_at, f.deleted_at, r.id AS revision_id, r.revision_no, r.trigger_id, r.schema_version, r.created_at AS revision_created_at FROM %i f LEFT JOIN %i r ON r.id = f.active_revision_id AND r.flow_id = f.id WHERE f.deleted_at IS NULL AND ( %s = '' OR f.name LIKE %s ) AND ( %d = -1 OR f.enabled = %d ) AND ( %s = '' OR r.trigger_id = %s ) AND ( %s = '' OR ( %s = 'enabled' AND f.enabled = 1 ) OR ( %s = 'disabled' AND f.enabled = 0 ) OR ( %s = 'unpublished' AND f.active_revision_id IS NOT NULL AND f.draft_cipher IS NOT NULL ) OR ( %s = 'failing' AND f.enabled = 1 AND ( SELECT d.status FROM %i d WHERE d.flow_id = f.id AND d.is_test = 0 ORDER BY d.created_at DESC, d.id DESC LIMIT 1 ) IN ( %s, %s, %s, %s ) ) ) ORDER BY f.updated_at DESC, f.id DESC LIMIT %d OFFSET %d",
					$flows,
					$revisions,
					$like,
					$like,
					$state,
					$state,
					$trigger,
					$trigger,
					$view,
					$view,
					$view,
					$view,
					$view,
					$deliveries,
					DeliveryRecord::FAILED,
					DeliveryRecord::UNKNOWN,
					DeliveryRecord::BLOCKED,
					DeliveryRecord::PREPARATION_FAILED,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		}

		$rows = Database::read( $wpdb, $rows );
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$records = array();
		foreach ( $rows as $row ) {
			$flow      = self::flow( $row );
			$records[] = array(
				$flow,
				null === $row['revision_id'] ? null : new RevisionRecord(
					(int) $row['revision_id'],
					$flow->id,
					$flow->uuid,
					(int) $row['revision_no'],
					(string) $row['trigger_id'],
					(int) $row['schema_version'],
					(string) $row['revision_created_at']
				),
			);
		}

		return array( $records, $total );
	}

	/**
	 * How many flows each view of the list holds, for its tabs and summary: all flows, then
	 * each of {@see self::VIEWS}. Search and other filters do not apply.
	 *
	 * @return array{all: int, enabled: int, disabled: int, failing: int, unpublished: int}
	 * @throws PersistenceException When the read fails.
	 */
	public function view_counts(): array {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS all_flows, COALESCE(SUM(f.enabled = 1), 0) AS enabled, COALESCE(SUM(f.enabled = 0), 0) AS disabled, COALESCE(SUM(f.active_revision_id IS NOT NULL AND f.draft_cipher IS NOT NULL), 0) AS unpublished, COALESCE(SUM(f.enabled = 1 AND ( SELECT d.status FROM %i d WHERE d.flow_id = f.id AND d.is_test = 0 ORDER BY d.created_at DESC, d.id DESC LIMIT 1 ) IN ( %s, %s, %s, %s )), 0) AS failing FROM %i f WHERE f.deleted_at IS NULL',
					$this->table( Schema::DELIVERIES ),
					DeliveryRecord::FAILED,
					DeliveryRecord::UNKNOWN,
					DeliveryRecord::BLOCKED,
					DeliveryRecord::PREPARATION_FAILED,
					$this->table( Schema::FLOWS )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $row ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return array(
			'all'         => (int) $row['all_flows'],
			'enabled'     => (int) $row['enabled'],
			'disabled'    => (int) $row['disabled'],
			'failing'     => (int) $row['failing'],
			'unpublished' => (int) $row['unpublished'],
		);
	}

	/**
	 * Renames a flow.
	 *
	 * @param int    $id            Flow ID.
	 * @param string $name          New name.
	 * @param int    $expected_lock Lock version the caller read.
	 * @param int    $user_id       Acting user.
	 * @throws PersistenceException When the name is invalid, or the flow is missing or changed.
	 */
	public function rename( int $id, string $name, int $expected_lock, int $user_id ): FlowRecord {
		$flow = $this->current( $id, $expected_lock );
		$name = RecordName::normalize( $name );
		$now  = $this->now();

		$wpdb = $this->wpdb;
		self::assert_guarded(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET name = %s, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$name,
					$user_id,
					$now,
					$flow->id,
					$expected_lock
				)
			)
		);

		return self::written( $flow, $now, name: $name );
	}

	/**
	 * One page of a flow's revisions, newest first, and how many it has.
	 *
	 * @param FlowRecord $flow     Flow.
	 * @param int        $page     Page, from 1.
	 * @param int        $per_page Revisions per page, 1 to `MAX_PAGE_SIZE`.
	 * @return array{0: list<RevisionRecord>, 1: int}
	 * @throws PersistenceException When the arguments are out of range or a read fails.
	 */
	public function revisions( FlowRecord $flow, int $page, int $per_page ): array {
		if ( $page < 1 || $per_page < 1 || $per_page > self::MAX_PAGE_SIZE ) {
			throw new PersistenceException( 'webhook_craft_invalid_page' );
		}

		$wpdb      = $this->wpdb;
		$revisions = $this->table( Schema::REVISIONS );
		$total     = Database::count( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE flow_id = %d', $revisions, $flow->id ) ) );
		$rows      = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, revision_no, trigger_id, schema_version, created_at FROM %i WHERE flow_id = %d ORDER BY revision_no DESC LIMIT %d OFFSET %d',
					$revisions,
					$flow->id,
					$per_page,
					( $page - 1 ) * $per_page
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$records = array();
		foreach ( $rows as $row ) {
			$records[] = new RevisionRecord(
				(int) $row['id'],
				$flow->id,
				$flow->uuid,
				(int) $row['revision_no'],
				(string) $row['trigger_id'],
				(int) $row['schema_version'],
				(string) $row['created_at']
			);
		}

		return array( $records, $total );
	}

	/**
	 * Stores an encrypted draft.
	 *
	 * @param int         $id            Flow ID.
	 * @param string|null $draft_json    Draft JSON, already checked by the caller; null removes the
	 *                                   draft, so the flow shows its published revision again.
	 * @param int         $expected_lock Lock version the caller read.
	 * @param int         $user_id       Acting user.
	 * @param string|null $name          New name, in the same update; null keeps it.
	 * @throws PersistenceException When the name is invalid, or the flow is missing or changed.
	 */
	public function save_draft( int $id, ?string $draft_json, int $expected_lock, int $user_id, ?string $name = null ): FlowRecord {
		$flow = $this->current( $id, $expected_lock );
		$name = null === $name ? $flow->name : RecordName::normalize( $name );
		$now  = $this->now();

		$wpdb = $this->wpdb;
		if ( null === $draft_json ) {
			self::assert_guarded(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET name = %s, draft_cipher = NULL, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
						$this->table( Schema::FLOWS ),
						$name,
						$user_id,
						$now,
						$flow->id,
						$expected_lock
					)
				)
			);

			return self::written( $flow, $now, name: $name, has_draft: false );
		}

		self::assert_guarded(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET name = %s, draft_cipher = %s, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$name,
					$this->vault->encrypt( $draft_json, self::draft_context( $flow ) ),
					$user_id,
					$now,
					$flow->id,
					$expected_lock
				)
			)
		);

		return self::written( $flow, $now, name: $name, has_draft: true );
	}

	/**
	 * Published flows that keep a draft, by ID after a given one: the drafts a one-time
	 * cleanup compares with their published revision ({@see FlowLifecycle::drop_published_drafts()}).
	 *
	 * @param int $after_id Only flows with a greater ID.
	 * @param int $limit    Most flows, 1 to FLOW_PAGE_SIZE.
	 * @return list<FlowRecord>
	 * @throws PersistenceException When the read fails.
	 */
	public function published_with_draft( int $after_id, int $limit ): array {
		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, uuid, name, enabled, active_revision_id, draft_cipher IS NOT NULL AS has_draft, lock_version, created_at, updated_at, deleted_at FROM %i WHERE id > %d AND draft_cipher IS NOT NULL AND active_revision_id IS NOT NULL AND deleted_at IS NULL ORDER BY id ASC LIMIT %d',
					$this->table( Schema::FLOWS ),
					$after_id,
					max( 1, min( self::FLOW_PAGE_SIZE, $limit ) )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return array_values( array_map( static fn ( array $row ): FlowRecord => self::flow( $row ), array_filter( $rows, 'is_array' ) ) );
	}

	/**
	 * Removes a draft the caller found equal to the published revision. Nothing the flow does
	 * changes, so its update time and author are kept; the lock version still moves, as for
	 * every write.
	 *
	 * @param int $id            Flow ID.
	 * @param int $expected_lock Lock version the caller read.
	 * @return bool Whether it was removed; false when the flow changed since it was read.
	 * @throws PersistenceException When the write fails.
	 */
	public function drop_draft( int $id, int $expected_lock ): bool {
		$wpdb    = $this->wpdb;
		$updated = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET draft_cipher = NULL, lock_version = lock_version + 1 WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$id,
					$expected_lock
				)
			)
		);

		return 1 === $updated;
	}

	/**
	 * The decrypted draft, or null when none is stored.
	 *
	 * @param FlowRecord $flow Flow.
	 * @throws PersistenceException When the read fails.
	 */
	public function draft( FlowRecord $flow ): ?string {
		$wpdb   = $this->wpdb;
		$cipher = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT draft_cipher FROM %i WHERE id = %d AND deleted_at IS NULL', $this->table( Schema::FLOWS ), $flow->id ) ) );

		return is_string( $cipher ) ? $this->vault->decrypt( $cipher, self::draft_context( $flow ) ) : null;
	}

	/**
	 * Publishes a definition as the flow's next revision and makes it active.
	 *
	 * @param int    $id             Flow ID.
	 * @param string $trigger_id     Trigger ID of the definition.
	 * @param int    $schema_version AST schema version.
	 * @param string $canonical_json Canonical definition JSON, already validated.
	 * @param int    $expected_lock  Lock version the caller read.
	 * @param int    $user_id        Acting user.
	 * @throws PersistenceException When the flow is missing or changed, a query fails, or the
	 *                              commit's outcome is unknown (`webhook_craft_commit_uncertain`).
	 * @throws \Throwable          Any other failure, after the transaction is rolled back.
	 */
	public function publish( int $id, string $trigger_id, int $schema_version, string $canonical_json, int $expected_lock, int $user_id ): RevisionRecord {
		$wpdb      = $this->wpdb;
		$flow      = $this->require( $id );
		$flows     = $this->table( Schema::FLOWS );
		$revisions = $this->table( Schema::REVISIONS );
		$now       = $this->now();

		// wpdb reconnects and replays a statement when the server has gone away; a replayed
		// statement would run on a new session, outside this transaction, and autocommit.
		// Every write is therefore guarded on the session that began the transaction, so a
		// replayed write changes nothing.
		// A saved draft that is exactly what is being published has nothing left to publish, so
		// it is removed with the publish. It is read at the lock version the publish expects;
		// a draft saved after this read changes the lock, and the guarded write then fails.
		$clear_draft = $flow->lock_version === $expected_lock && $flow->has_draft && $this->draft( $flow ) === $canonical_json ? 1 : 0;

		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			if ( $this->session() !== $session ) {
				throw new PersistenceException( 'webhook_craft_database_error' );
			}

			$locked = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET lock_version = lock_version + 1, draft_cipher = IF( %d = 1, NULL, draft_cipher ), updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL AND CONNECTION_ID() = %d',
						$flows,
						$clear_draft,
						$user_id,
						$now,
						$flow->id,
						$expected_lock,
						$session
					)
				)
			);
			if ( 1 !== $locked ) {
				throw new PersistenceException( $this->session() === $session ? 'webhook_craft_flow_conflict' : 'webhook_craft_database_error' );
			}

			$number = 1 + Database::count( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(revision_no), 0) FROM %i WHERE flow_id = %d FOR UPDATE', $revisions, $flow->id ) ) );

			$inserted = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'INSERT INTO %i (flow_id, revision_no, trigger_id, schema_version, definition_cipher, checksum, created_by, created_at) SELECT %d, %d, %s, %d, %s, %s, %d, %s FROM DUAL WHERE CONNECTION_ID() = %d',
						$revisions,
						$flow->id,
						$number,
						$trigger_id,
						$schema_version,
						$this->vault->encrypt( $canonical_json, self::revision_context( $flow->uuid, $number ) ),
						hash( 'sha256', $canonical_json ),
						$user_id,
						$now,
						$session
					)
				)
			);
			if ( 1 !== $inserted || $wpdb->insert_id < 1 ) {
				throw new PersistenceException( 'webhook_craft_database_error' );
			}

			$revision_id = (int) $wpdb->insert_id;
			$pointed     = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET active_revision_id = %d WHERE id = %d AND lock_version = %d AND CONNECTION_ID() = %d',
						$flows,
						$revision_id,
						$flow->id,
						$expected_lock + 1,
						$session
					)
				)
			);
			if ( 1 !== $pointed ) {
				throw new PersistenceException( 'webhook_craft_database_error' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		// A failed COMMIT, or one replayed on a new session (which commits nothing), leaves
		// the outcome unknown to this request.
		if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error || ! $this->is_session( $session ) ) {
			$wpdb->query( 'ROLLBACK' );

			throw new PersistenceException( 'webhook_craft_commit_uncertain' );
		}

		// Built from what was written: a failed read now would misreport a committed publish.
		return new RevisionRecord( $revision_id, $flow->id, $flow->uuid, $number, $trigger_id, $schema_version, $now );
	}

	/**
	 * The current database session ID.
	 *
	 * @throws PersistenceException When the query fails.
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
	 * Whether the current session is still the given one; false when that cannot be read.
	 *
	 * @param int $session Session ID.
	 */
	private function is_session( int $session ): bool {
		try {
			return $this->session() === $session;
		} catch ( PersistenceException ) {
			return false;
		}
	}

	/**
	 * A revision.
	 *
	 * @param int $revision_id Revision ID.
	 * @throws PersistenceException When the read fails.
	 */
	public function revision( int $revision_id ): ?RevisionRecord {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT r.id, r.flow_id, f.uuid AS flow_uuid, r.revision_no, r.trigger_id, r.schema_version, r.created_at FROM %i r INNER JOIN %i f ON f.id = r.flow_id WHERE r.id = %d',
					$this->table( Schema::REVISIONS ),
					$this->table( Schema::FLOWS ),
					$revision_id
				),
				ARRAY_A
			)
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return new RevisionRecord(
			(int) $row['id'],
			(int) $row['flow_id'],
			(string) $row['flow_uuid'],
			(int) $row['revision_no'],
			(string) $row['trigger_id'],
			(int) $row['schema_version'],
			(string) $row['created_at']
		);
	}

	/**
	 * One page of the active revisions of the enabled, published, not deleted flows on a
	 * trigger, ordered by flow ID and starting after `$after_flow_id`. The revision must be the
	 * flow's own. A page shorter than `$limit` is the last.
	 *
	 * @param string $trigger_id    Trigger ID.
	 * @param int    $after_flow_id Flow ID the page starts after; 0 for the first page.
	 * @param int    $limit         Most revisions returned.
	 * @return list<RevisionRecord>
	 * @throws PersistenceException When the read fails.
	 */
	public function active_for_trigger( string $trigger_id, int $after_flow_id = 0, int $limit = self::FLOW_PAGE_SIZE ): array {
		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.id, r.flow_id, f.uuid AS flow_uuid, r.revision_no, r.trigger_id, r.schema_version, r.created_at FROM %i f INNER JOIN %i r ON r.id = f.active_revision_id AND r.flow_id = f.id WHERE f.enabled = 1 AND f.deleted_at IS NULL AND r.trigger_id = %s AND f.id > %d ORDER BY f.id LIMIT %d',
					$this->table( Schema::FLOWS ),
					$this->table( Schema::REVISIONS ),
					$trigger_id,
					$after_flow_id,
					$limit
				),
				ARRAY_A
			)
		);

		$revisions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$revisions[] = new RevisionRecord(
					(int) $row['id'],
					(int) $row['flow_id'],
					(string) $row['flow_uuid'],
					(int) $row['revision_no'],
					(string) $row['trigger_id'],
					(int) $row['schema_version'],
					(string) $row['created_at']
				);
			}
		}

		return $revisions;
	}

	/**
	 * One page of the active revisions of every enabled, published, not deleted flow, ordered
	 * by flow ID and starting after `$after_flow_id`. A page shorter than `$limit` is the last.
	 *
	 * @param int $after_flow_id Flow ID the page starts after; 0 for the first page.
	 * @param int $limit         Most revisions returned.
	 * @return list<RevisionRecord>
	 * @throws PersistenceException When the read fails.
	 */
	public function active_enabled( int $after_flow_id = 0, int $limit = self::FLOW_PAGE_SIZE ): array {
		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.id, r.flow_id, f.uuid AS flow_uuid, r.revision_no, r.trigger_id, r.schema_version, r.created_at FROM %i f INNER JOIN %i r ON r.id = f.active_revision_id AND r.flow_id = f.id WHERE f.enabled = 1 AND f.deleted_at IS NULL AND f.id > %d ORDER BY f.id LIMIT %d',
					$this->table( Schema::FLOWS ),
					$this->table( Schema::REVISIONS ),
					$after_flow_id,
					max( 1, $limit )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $rows ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$revisions = array();
		foreach ( $rows as $row ) {
			$revisions[] = new RevisionRecord(
				(int) $row['id'],
				(int) $row['flow_id'],
				(string) $row['flow_uuid'],
				(int) $row['revision_no'],
				(string) $row['trigger_id'],
				(int) $row['schema_version'],
				(string) $row['created_at']
			);
		}

		return $revisions;
	}

	/**
	 * The flow's active revision, which must belong to that flow.
	 *
	 * @param FlowRecord $flow Flow.
	 * @throws PersistenceException When the flow is unpublished (`webhook_craft_flow_not_published`),
	 *                              its pointer names another flow's or a missing revision
	 *                              (`webhook_craft_revision_mismatch`), or the read fails.
	 */
	public function active_revision( FlowRecord $flow ): RevisionRecord {
		if ( null === $flow->active_revision_id ) {
			throw new PersistenceException( 'webhook_craft_flow_not_published' );
		}

		$revision = $this->revision( $flow->active_revision_id );
		if ( null === $revision || $revision->flow_id !== $flow->id || $revision->flow_uuid !== $flow->uuid ) {
			throw new PersistenceException( 'webhook_craft_revision_mismatch' );
		}

		return $revision;
	}

	/**
	 * The decrypted, checksum-verified canonical definition of a revision.
	 *
	 * @param RevisionRecord $revision Revision.
	 * @throws PersistenceException When it is missing, does not match its checksum, or the read fails.
	 */
	public function definition( RevisionRecord $revision ): string {
		$wpdb = $this->wpdb;
		$row  = Database::read( $wpdb, $wpdb->get_row( $wpdb->prepare( 'SELECT definition_cipher, checksum FROM %i WHERE id = %d AND flow_id = %d', $this->table( Schema::REVISIONS ), $revision->id, $revision->flow_id ), ARRAY_A ) );

		if ( ! is_array( $row ) ) {
			throw new PersistenceException( 'webhook_craft_revision_not_found' );
		}

		$json = $this->vault->decrypt( (string) $row['definition_cipher'], self::revision_context( $revision->flow_uuid, $revision->revision_no ) );
		if ( ! hash_equals( (string) $row['checksum'], hash( 'sha256', $json ) ) ) {
			throw new PersistenceException( 'webhook_craft_revision_corrupt' );
		}

		return $json;
	}

	/**
	 * Enables or disables a flow.
	 *
	 * @param int  $id            Flow ID.
	 * @param bool $enabled       Whether it dispatches events.
	 * @param int  $expected_lock Lock version the caller read.
	 * @param int  $user_id       Acting user.
	 * @throws PersistenceException When the flow is missing or changed.
	 */
	public function set_enabled( int $id, bool $enabled, int $expected_lock, int $user_id ): FlowRecord {
		$flow = $this->current( $id, $expected_lock );
		$now  = $this->now();

		$wpdb = $this->wpdb;
		self::assert_guarded(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET enabled = %d, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$enabled ? 1 : 0,
					$user_id,
					$now,
					$flow->id,
					$expected_lock
				)
			)
		);

		return self::written( $flow, $now, enabled: $enabled );
	}

	/**
	 * Soft-deletes a flow: disabled and hidden; revisions are kept.
	 *
	 * @param int $id            Flow ID.
	 * @param int $expected_lock Lock version the caller read.
	 * @param int $user_id       Acting user.
	 * @throws PersistenceException When the flow is missing or changed.
	 */
	public function delete( int $id, int $expected_lock, int $user_id ): void {
		$wpdb = $this->wpdb;
		self::assert_guarded(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET enabled = 0, deleted_at = %s, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d AND lock_version = %d AND deleted_at IS NULL',
					$this->table( Schema::FLOWS ),
					$this->now(),
					$user_id,
					$this->now(),
					$this->require( $id )->id,
					$expected_lock
				)
			)
		);
	}

	/**
	 * Encryption context of a flow's draft.
	 *
	 * @param FlowRecord $flow Flow.
	 */
	public static function draft_context( FlowRecord $flow ): string {
		return 'flow:' . $flow->uuid . ':draft';
	}

	/**
	 * Encryption context of a revision's definition.
	 *
	 * @param string $flow_uuid   Flow UUID.
	 * @param int    $revision_no Revision number.
	 */
	public static function revision_context( string $flow_uuid, int $revision_no ): string {
		return 'flow:' . $flow_uuid . ':revision:' . $revision_no;
	}

	/**
	 * The flow as a write expects it: it exists and still has the caller's lock version.
	 * Every change bumps the lock version, so a guarded write that then succeeds changed
	 * exactly this record.
	 *
	 * @param int $id            Flow ID.
	 * @param int $expected_lock Lock version the caller read.
	 * @throws PersistenceException When the flow is missing or has changed.
	 */
	private function current( int $id, int $expected_lock ): FlowRecord {
		$flow = $this->require( $id );
		if ( $flow->lock_version !== $expected_lock ) {
			throw new PersistenceException( 'webhook_craft_flow_conflict' );
		}

		return $flow;
	}

	/**
	 * A flow after a guarded write, built from the values written rather than read back: a
	 * read after the write could fail although the write is done (ADR-0015 §4, ADR-0019).
	 *
	 * @param FlowRecord  $before    The flow the write expected (see `current()`).
	 * @param string      $now       Time written.
	 * @param string|null $name      Name written; null keeps it.
	 * @param bool|null   $enabled   Enabled state written; null keeps it.
	 * @param bool|null   $has_draft Whether a draft was written; null keeps it.
	 */
	private static function written( FlowRecord $before, string $now, ?string $name = null, ?bool $enabled = null, ?bool $has_draft = null ): FlowRecord {
		return new FlowRecord(
			$before->id,
			$before->uuid,
			$name ?? $before->name,
			$enabled ?? $before->enabled,
			$before->active_revision_id,
			$has_draft ?? $before->has_draft,
			$before->lock_version + 1,
			$before->created_at,
			$now,
			null
		);
	}

	/**
	 * A flow after a publish, built from the values written.
	 *
	 * @param FlowRecord     $before     The flow the publish expected: its lock version is the one
	 *                                   the publish was given.
	 * @param RevisionRecord $revision   The new revision.
	 * @param bool           $draft_kept Whether a draft remains: one that differs from what was
	 *                                   published (see {@see self::publish()}).
	 */
	public static function published( FlowRecord $before, RevisionRecord $revision, bool $draft_kept ): FlowRecord {
		return new FlowRecord(
			$before->id,
			$before->uuid,
			$before->name,
			$before->enabled,
			$revision->id,
			$before->has_draft && $draft_kept,
			$before->lock_version + 1,
			$before->created_at,
			$revision->created_at,
			null
		);
	}

	/**
	 * Checks that a guarded update changed exactly the one row: the lock version still
	 * matched, and it was bumped.
	 *
	 * @param \wpdb    $wpdb    Database that ran the update.
	 * @param int|bool $updated Result of `$wpdb->query()`.
	 * @throws PersistenceException When it failed (`webhook_craft_database_error`) or the lock
	 *                              version was stale (`webhook_craft_flow_conflict`).
	 */
	private static function assert_guarded( \wpdb $wpdb, int|bool $updated ): void {
		if ( 1 !== Database::rows( $wpdb, $updated ) ) {
			throw new PersistenceException( 'webhook_craft_flow_conflict' );
		}
	}

	/**
	 * A flow that must exist.
	 *
	 * @param int $id Flow ID.
	 * @throws PersistenceException When it does not.
	 */
	private function require( int $id ): FlowRecord {
		$flow = $this->find( $id );
		if ( null === $flow ) {
			throw new PersistenceException( 'webhook_craft_flow_not_found' );
		}

		return $flow;
	}

	/**
	 * A flow record from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function flow( array $row ): FlowRecord {
		return new FlowRecord(
			(int) $row['id'],
			(string) $row['uuid'],
			(string) $row['name'],
			'1' === (string) $row['enabled'],
			null === $row['active_revision_id'] ? null : (int) $row['active_revision_id'],
			'1' === (string) $row['has_draft'],
			(int) $row['lock_version'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
			null === $row['deleted_at'] ? null : (string) $row['deleted_at']
		);
	}

	/**
	 * A full table name.
	 *
	 * @param string $table Table constant.
	 */
	private function table( string $table ): string {
		return $this->wpdb->prefix . $table;
	}

	/**
	 * Current UTC time as a DATETIME string.
	 */
	private function now(): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
