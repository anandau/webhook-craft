<?php
/**
 * Delivery retention.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * Ends work that waited too long, and purges finished deliveries past the retention period
 * (ARCHITECTURE.md §11.2 step 7; D67; ADR-0027).
 *
 * - **Waiting too long:** a queued or retrying delivery created more than `MAX_WAITING_DAYS`
 *   ago is cancelled with `webhook_craft_waiting_expired` and no attempt. No new status: it
 *   is an ordinary cancellation (§11.1). A delivery being sent is never touched.
 * - **Replay families:** an original delivery and every replay made from it or from its
 *   replays. Replay numbers are found by looking for each number in turn (ADR-0021), so a
 *   family is purged only as a whole: every member finished (`terminal_at` set and a terminal
 *   status) before the cut-off. A member still waiting, or finished recently, keeps the whole
 *   family. Numbering and the one-replay-per-view confirmation therefore never restart.
 * - **Concurrency:** a family is read again with locking reads inside the transaction that
 *   deletes it, so a replay written at the same moment either waits for the purge or is seen
 *   by it. The delete is conditional on the same rules and must remove exactly the members
 *   read, or the transaction is rolled back. A replay that was written while its original was
 *   being purged has no parent left; it is the root of its own family from then on.
 * - **Bounds:** at most `$limit` deliveries are deleted per call, and at most `SCAN_LIMIT`
 *   families are looked at, so one call is short even when old families are kept. Attempts
 *   are deleted with their delivery, in the same transaction.
 */
final class DeliveryRetention {

	public const MAX_WAITING_DAYS = 7;

	public const WAITING_EXPIRED = 'webhook_craft_waiting_expired';

	/**
	 * Families looked at per call.
	 */
	public const SCAN_LIMIT = 1000;

	/**
	 * Members of one family, at most; a larger family is left for manual cleanup.
	 */
	public const MAX_FAMILY = 500;

	/**
	 * Families read per query.
	 */
	private const PAGE = 50;

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb  Database.
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Cancels waiting deliveries created more than MAX_WAITING_DAYS ago.
	 *
	 * @param int $limit Most deliveries changed.
	 * @return int Deliveries cancelled.
	 * @throws PersistenceException When the update fails.
	 */
	public function expire_waiting( int $limit ): int {
		$wpdb = $this->wpdb;
		$now  = $this->at( 0 );

		return Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET status = %s, last_error_code = %s, next_attempt_at = NULL, terminal_at = %s, updated_at = %s WHERE status IN (%s, %s) AND created_at < %s ORDER BY id LIMIT %d',
					$this->table( Schema::DELIVERIES ),
					DeliveryRecord::CANCELLED,
					self::WAITING_EXPIRED,
					$now,
					$now,
					DeliveryRecord::QUEUED,
					DeliveryRecord::RETRY_WAIT,
					$this->at( -self::MAX_WAITING_DAYS * DAY_IN_SECONDS ),
					max( 1, $limit )
				)
			)
		);
	}

	/**
	 * Purges whole replay families that finished more than `$days` days ago.
	 *
	 * @param int $days  Retention period in days.
	 * @param int $limit Most deliveries deleted.
	 * @return int Deliveries deleted.
	 * @throws PersistenceException When a query fails.
	 */
	public function purge( int $days, int $limit ): int {
		$cutoff  = $this->at( -max( 1, $days ) * DAY_IN_SECONDS );
		$limit   = max( 1, $limit );
		$deleted = 0;
		$scanned = 0;
		$after   = array( '', 0 );

		while ( $deleted < $limit && $scanned < self::SCAN_LIMIT ) {
			$roots = $this->roots( $cutoff, $after );
			if ( array() === $roots ) {
				break;
			}

			foreach ( $roots as $root ) {
				++$scanned;
				$after = $root;
				if ( $deleted >= $limit || $scanned > self::SCAN_LIMIT ) {
					break;
				}

				$deleted += $this->purge_family( $root[1], $cutoff );
			}
		}

		return $deleted;
	}

	/**
	 * The next family roots that finished before the cut-off: deliveries with no parent, or
	 * whose parent is gone, in `(terminal_at, id)` order after a cursor.
	 *
	 * @param string            $cutoff Cut-off, UTC.
	 * @param array{string,int} $after  Cursor: the last root's `terminal_at` and ID.
	 * @return list<array{string,int}>
	 * @throws PersistenceException When the read fails.
	 */
	private function roots( string $cutoff, array $after ): array {
		$wpdb  = $this->wpdb;
		$table = $this->table( Schema::DELIVERIES );
		$rows  = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT d.id, d.terminal_at FROM %i d LEFT JOIN %i p ON p.id = d.parent_delivery_id WHERE d.terminal_at IS NOT NULL AND d.terminal_at < %s AND ( d.parent_delivery_id IS NULL OR p.id IS NULL ) AND ( d.terminal_at > %s OR ( d.terminal_at = %s AND d.id > %d ) ) ORDER BY d.terminal_at, d.id LIMIT %d',
					$table,
					$table,
					$cutoff,
					$after[0],
					$after[0],
					$after[1],
					self::PAGE
				),
				ARRAY_A
			)
		);

		$roots = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && is_numeric( $row['id'] ?? null ) && is_string( $row['terminal_at'] ?? null ) ) {
				$roots[] = array( $row['terminal_at'], (int) $row['id'] );
			}
		}

		return $roots;
	}

	/**
	 * Deletes one family and its attempts when every member may go.
	 *
	 * @param int    $root   Root delivery ID.
	 * @param string $cutoff Cut-off, UTC.
	 * @return int Deliveries deleted: the family size, or 0 when it is kept.
	 * @throws PersistenceException When a query or the commit fails.
	 * @throws \Throwable What a failed step threw, after the rollback.
	 */
	private function purge_family( int $root, string $cutoff ): int {
		$wpdb    = $this->wpdb;
		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			$family = $this->family( $root );
			if ( null === $family || ! $this->all_expired( $family, $cutoff ) ) {
				$this->rollback( $session );

				return 0;
			}

			$deliveries = $this->table( Schema::DELIVERIES );
			Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'DELETE FROM %i WHERE delivery_id IN (' . implode( ', ', array_fill( 0, count( $family ), '%d' ) ) . ') AND CONNECTION_ID() = %d',
						array_merge( array( $this->table( Schema::ATTEMPTS ) ), $family, array( $session ) )
					)
				)
			);
			$removed = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $family ), '%d' ) ) . ') AND terminal_at IS NOT NULL AND terminal_at < %s AND status IN (' . implode( ', ', array_fill( 0, count( DeliveryRecord::TERMINAL ), '%s' ) ) . ') AND CONNECTION_ID() = %d',
						array_merge( array( $deliveries ), $family, array( $cutoff ), DeliveryRecord::TERMINAL, array( $session ) )
					)
				)
			);
			if ( count( $family ) !== $removed ) {
				$this->rollback( $session );

				return 0;
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		$this->commit( $session );

		return $removed;
	}

	/**
	 * A family's member IDs, root first, read with locking reads so no replay can be added
	 * to it until the transaction ends; null when it is larger than MAX_FAMILY.
	 *
	 * @param int $root Root delivery ID.
	 * @return list<int>|null
	 * @throws PersistenceException When a read fails.
	 */
	private function family( int $root ): ?array {
		$wpdb    = $this->wpdb;
		$table   = $this->table( Schema::DELIVERIES );
		$members = array();
		$level   = array( $root );

		$found = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $table, $root ) ) );
		if ( null === $found ) {
			return array();
		}

		while ( array() !== $level ) {
			$members = array_merge( $members, $level );
			if ( count( $members ) > self::MAX_FAMILY ) {
				return null;
			}

			$children = Database::read(
				$wpdb,
				$wpdb->get_col(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE parent_delivery_id IN (' . implode( ', ', array_fill( 0, count( $level ), '%d' ) ) . ') ORDER BY id FOR UPDATE',
						array_merge( array( $table ), $level )
					)
				)
			);

			$level = array();
			foreach ( is_array( $children ) ? $children : array() as $child ) {
				if ( is_numeric( $child ) && ! in_array( (int) $child, $members, true ) ) {
					$level[] = (int) $child;
				}
			}
		}

		return $members;
	}

	/**
	 * Whether every member finished before the cut-off.
	 *
	 * @param int[]  $family Member IDs.
	 * @param string $cutoff Cut-off, UTC.
	 * @throws PersistenceException When the read fails.
	 * @phpstan-param list<int> $family
	 */
	private function all_expired( array $family, string $cutoff ): bool {
		if ( array() === $family ) {
			return false;
		}

		$wpdb = $this->wpdb;
		$kept = Database::count(
			$wpdb,
			$wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $family ), '%d' ) ) . ') AND ( terminal_at IS NULL OR terminal_at >= %s OR status NOT IN (' . implode( ', ', array_fill( 0, count( DeliveryRecord::TERMINAL ), '%s' ) ) . ') )',
					array_merge( array( $this->table( Schema::DELIVERIES ) ), $family, array( $cutoff ), DeliveryRecord::TERMINAL )
				)
			)
		);

		return 0 === $kept;
	}

	/**
	 * Rolls back, and checks the session survived.
	 *
	 * @param int $session Connection ID.
	 * @throws PersistenceException When the session changed.
	 */
	private function rollback( int $session ): void {
		$this->wpdb->query( 'ROLLBACK' );
		if ( $this->session() !== $session ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}
	}

	/**
	 * Commits, on the session that began the transaction.
	 *
	 * @param int $session Connection ID.
	 * @throws PersistenceException When the commit is not certain.
	 */
	private function commit( int $session ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error || $this->session() !== $session ) {
			$wpdb->query( 'ROLLBACK' );

			throw new PersistenceException( 'webhook_craft_commit_uncertain' );
		}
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
	 * A table name.
	 *
	 * @param string $table Unprefixed name.
	 */
	private function table( string $table ): string {
		return $this->wpdb->prefix . $table;
	}

	/**
	 * A UTC time relative to now.
	 *
	 * @param int $seconds Offset.
	 */
	private function at( int $seconds ): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( sprintf( '%+d seconds', $seconds ) )->format( 'Y-m-d H:i:s' );
	}
}
