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
 *   deletes it, every member included. A replay locks the delivery it replays before it
 *   counts and writes (`DeliveryRepository::replay_confirmed()`), so the two take turns: a
 *   replay that waited for a purge finds its delivery gone and is refused, and a purge that
 *   waited for a replay finds the new replay and keeps the family. The delete is conditional
 *   on the same rules and must remove exactly the members read, or it is rolled back. A
 *   replay whose original is gone some other way is the root of its own family.
 * - **Bounds:** at most `$limit` deliveries are deleted per call (a larger family alone, in a
 *   call that starts with it), at most `SCAN_LIMIT` families are looked at, and no read
 *   returns more than one family's limit. The caller keeps the cursor between calls, so kept
 *   families do not hold back later ones. Attempts are deleted with their delivery.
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
	 * The cursor before every root.
	 */
	public const START = array( '', 0 );

	/**
	 * Families read per query.
	 */
	private const PAGE = 50;

	/**
	 * `purge_family()`: the family has more than MAX_FAMILY members and is kept.
	 */
	private const TOO_LARGE = -1;

	/**
	 * `purge_family()`: the family does not fit in what is left of the batch.
	 */
	private const NO_ROOM = -2;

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
	 * Deliveries cancelled for waiting too long in the last `$days` days, whichever step
	 * cancelled them (the claim or a retention pass), and when the last one was cancelled.
	 * Each is counted once. The window is applied here, not left to the purge: a family kept
	 * by a recent replay, or not purged yet, keeps older cancellations that are not counted.
	 * The cut-off is the purge's: cancelled at or after now minus `$days` days.
	 *
	 * @param int $days The window in days, the retention period.
	 * @return array{count: int, last_at: string|null}
	 * @throws PersistenceException When the read fails.
	 */
	public function expired( int $days ): array {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			$wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS n, MAX(terminal_at) AS last_at FROM %i WHERE status = %s AND last_error_code = %s AND terminal_at >= %s',
					$this->table( Schema::DELIVERIES ),
					DeliveryRecord::CANCELLED,
					self::WAITING_EXPIRED,
					$this->at( -max( 1, $days ) * DAY_IN_SECONDS )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $row ) || ! is_numeric( $row['n'] ?? null ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return array(
			'count'   => (int) $row['n'],
			'last_at' => isset( $row['last_at'] ) && is_string( $row['last_at'] ) ? $row['last_at'] : null,
		);
	}

	/**
	 * What a retention pass would do, changing nothing (`wp webhook-craft prune --dry-run`):
	 * the waiting deliveries older than the waiting limit, which it would cancel, and the
	 * finished deliveries older than the retention period. A replay family is purged only as
	 * a whole, so fewer may be purged than are counted here.
	 *
	 * @param int $days Retention period in days.
	 * @return array{waiting_to_expire: int, purgeable: int}
	 * @throws PersistenceException When a read fails.
	 */
	public function preview( int $days ): array {
		$wpdb  = $this->wpdb;
		$table = $this->table( Schema::DELIVERIES );
		$wait  = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND created_at < %s', $table, DeliveryRecord::QUEUED, DeliveryRecord::RETRY_WAIT, $this->at( -self::MAX_WAITING_DAYS * DAY_IN_SECONDS ) ) ) );
		$done  = Database::read( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE terminal_at IS NOT NULL AND terminal_at < %s', $table, $this->at( -max( 1, $days ) * DAY_IN_SECONDS ) ) ) );
		if ( ! is_numeric( $wait ) || ! is_numeric( $done ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return array(
			'waiting_to_expire' => (int) $wait,
			'purgeable'         => (int) $done,
		);
	}

	/**
	 * Purges whole replay families that finished more than `$days` days ago, continuing after
	 * the cursor the previous pass returned.
	 *
	 * - At most `$limit` deliveries are deleted. A family that does not fit in what is left
	 *   waits for the next pass, from the same place; a family larger than `$limit` is purged
	 *   alone, in a pass that starts with it.
	 * - A family of more than `MAX_FAMILY` members is kept and counted in `too_large`.
	 * - At the end of the roots the cursor starts again from the beginning (`wrapped`), so
	 *   families kept because of a recent replay are looked at again in the next cycle, and do
	 *   not hold back the families after them.
	 *
	 * @param int               $days  Retention period in days.
	 * @param int               $limit Most deliveries deleted.
	 * @param array{string,int} $after The cursor the previous pass returned; the start by default.
	 * @return array{purged: int, after: array{string,int}, too_large: int, wrapped: bool}
	 * @throws PersistenceException When a query fails.
	 */
	public function purge( int $days, int $limit, array $after = self::START ): array {
		$cutoff    = $this->at( -max( 1, $days ) * DAY_IN_SECONDS );
		$limit     = max( 1, $limit );
		$deleted   = 0;
		$scanned   = 0;
		$too_large = 0;
		$wrapped   = false;

		while ( $deleted < $limit && $scanned < self::SCAN_LIMIT ) {
			$roots = $this->roots( $cutoff, $after );
			if ( array() === $roots ) {
				$after   = self::START;
				$wrapped = true;
				break;
			}

			foreach ( $roots as $root ) {
				if ( $deleted >= $limit || $scanned >= self::SCAN_LIMIT ) {
					break 2;
				}
				++$scanned;

				$room   = 0 === $deleted ? max( $limit, self::MAX_FAMILY ) : $limit - $deleted;
				$result = $this->purge_family( $root[1], $cutoff, $room );
				if ( self::NO_ROOM === $result ) {
					// Not advanced: the next pass starts with this family.
					break 2;
				}

				$after = $root;
				if ( self::TOO_LARGE === $result ) {
					++$too_large;
				} else {
					$deleted += $result;
				}
			}
		}

		return array(
			'purged'    => $deleted,
			'after'     => $after,
			'too_large' => $too_large,
			'wrapped'   => $wrapped,
		);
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
	 * @param int    $room   Most deliveries this family may have to be deleted now.
	 * @return int Deliveries deleted: the family size, 0 when it is kept, TOO_LARGE, or NO_ROOM.
	 * @throws PersistenceException When a query or the commit fails.
	 * @throws \Throwable What a failed step threw, after the rollback.
	 */
	private function purge_family( int $root, string $cutoff, int $room ): int {
		$wpdb    = $this->wpdb;
		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			$family = $this->family( $root );
			if ( null === $family ) {
				$this->rollback( $session );

				return self::TOO_LARGE;
			}
			if ( ! $this->all_expired( $family, $cutoff ) ) {
				$this->rollback( $session );

				return 0;
			}
			if ( count( $family ) > $room ) {
				$this->rollback( $session );

				return self::NO_ROOM;
			}

			$deliveries = $this->table( Schema::DELIVERIES );
			// Attempts and reveal audit records go with their deliveries (ADR-0028).
			foreach ( array( Schema::ATTEMPTS, Schema::REVEALS ) as $table ) {
				Database::rows(
					$wpdb,
					$wpdb->query(
						(string) $wpdb->prepare(
							'DELETE FROM %i WHERE delivery_id IN (' . implode( ', ', array_fill( 0, count( $family ), '%d' ) ) . ') AND CONNECTION_ID() = %d',
							array_merge( array( $this->table( $table ) ), $family, array( $session ) )
						)
					)
				);
			}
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
	 * to it until the transaction ends; null when it is larger than MAX_FAMILY. No read
	 * returns more rows than the family may still have, plus one.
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

			// Never more children than the family may still have, plus one to see it is over.
			$children = Database::read(
				$wpdb,
				$wpdb->get_col(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE parent_delivery_id IN (' . implode( ', ', array_fill( 0, count( $level ), '%d' ) ) . ') ORDER BY id LIMIT %d FOR UPDATE',
						array_merge( array( $table ), $level, array( self::MAX_FAMILY - count( $members ) + 1 ) )
					)
				)
			);

			$level = array();
			foreach ( is_array( $children ) ? $children : array() as $child ) {
				if ( is_numeric( $child ) && ! in_array( (int) $child, $members, true ) ) {
					$level[] = (int) $child;
				}
			}
			if ( count( $members ) + count( $level ) > self::MAX_FAMILY ) {
				return null;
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
