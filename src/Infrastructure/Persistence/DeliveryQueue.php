<?php
/**
 * Delivery queue.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * State changes of queued deliveries (ARCHITECTURE.md §11.1, §11.2 steps 4–6; ADR-0004,
 * ADR-0017).
 *
 * - **Claim.** One conditional UPDATE moves a due `queued` or `retry_wait` row to `sending`
 *   with a random lease token, `lease_until` and the attempt count raised; the attempt row is
 *   inserted in the same short transaction, committed before any network call. Only one
 *   claim can win.
 * - **Finish.** The final state and the attempt's outcome are written together, conditioned
 *   on the row still being `sending` under the same lease token. A stale writer (its lease
 *   expired and the row moved on) changes nothing.
 * - **Lease expiry.** A `sending` row whose lease ran out becomes `unknown`, never resent: the
 *   request may have reached the receiver.
 * - Multi-statement writes are guarded on the database session that began the transaction,
 *   as in `FlowRepository::publish()`: a statement wpdb replays on a new session after a
 *   reconnect changes nothing. Every query is checked.
 */
final class DeliveryQueue {

	/**
	 * States a claim may start from.
	 */
	private const CLAIMABLE = array( DeliveryRecord::QUEUED, DeliveryRecord::RETRY_WAIT );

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
	 * Claims a due delivery and starts its next attempt, or returns null when it is not due,
	 * not claimable, out of attempts, or another worker won. A waiting delivery created more
	 * than `DeliveryRetention::MAX_WAITING_DAYS` ago is cancelled instead, with
	 * `webhook_craft_waiting_expired` and no attempt, and null is returned.
	 *
	 * @param int $delivery_id   Delivery ID.
	 * @param int $lease_seconds Lease length; longer than the longest request.
	 * @throws PersistenceException When a query fails or the commit is uncertain.
	 * @throws \Throwable          Any other failure, after the transaction is rolled back.
	 */
	public function claim( int $delivery_id, int $lease_seconds ): ?Claim {
		$wpdb       = $this->wpdb;
		$deliveries = $this->table( Schema::DELIVERIES );
		$now        = $this->now();
		$token      = bin2hex( random_bytes( 32 ) );
		$cutoff     = $this->at( -DeliveryRetention::MAX_WAITING_DAYS * DAY_IN_SECONDS );

		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			// Work that waited longer than the limit is never sent, whatever ran first (D67;
			// ADR-0027): it is cancelled here, with no attempt, and not claimed.
			$expired = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET status = %s, last_error_code = %s, next_attempt_at = NULL, terminal_at = %s, updated_at = %s WHERE id = %d AND status IN (%s, %s) AND created_at < %s AND CONNECTION_ID() = %d',
						$deliveries,
						DeliveryRecord::CANCELLED,
						DeliveryRetention::WAITING_EXPIRED,
						$now,
						$now,
						$delivery_id,
						self::CLAIMABLE[0],
						self::CLAIMABLE[1],
						$cutoff,
						$session
					)
				)
			);
			if ( 0 !== $expired ) {
				$this->commit( $session );

				return null;
			}

			$claimed = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'UPDATE %i SET status = %s, lease_token = %s, lease_until = %s, attempt_count = attempt_count + 1, updated_at = %s WHERE id = %d AND status IN (%s, %s) AND next_attempt_at <= %s AND created_at >= %s AND attempt_count < max_attempts AND CONNECTION_ID() = %d',
						$deliveries,
						DeliveryRecord::SENDING,
						$token,
						$this->at( $lease_seconds ),
						$now,
						$delivery_id,
						self::CLAIMABLE[0],
						self::CLAIMABLE[1],
						$now,
						$cutoff,
						$session
					)
				)
			);
			if ( 1 !== $claimed ) {
				$wpdb->query( 'ROLLBACK' );
				if ( ! $this->is_session( $session ) ) {
					throw new PersistenceException( 'webhook_craft_database_error' );
				}

				return null;
			}

			$attempt_no = Database::count( $wpdb, $wpdb->get_var( $wpdb->prepare( 'SELECT attempt_count FROM %i WHERE id = %d AND lease_token = %s', $deliveries, $delivery_id, $token ) ) );
			$inserted   = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						'INSERT INTO %i (delivery_id, attempt_no, started_at, outcome) SELECT %d, %d, %s, %s FROM DUAL WHERE CONNECTION_ID() = %d',
						$this->table( Schema::ATTEMPTS ),
						$delivery_id,
						$attempt_no,
						$now,
						AttemptOutcome::SENDING,
						$session
					)
				)
			);
			if ( $attempt_no < 1 || 1 !== $inserted ) {
				throw new PersistenceException( 'webhook_craft_database_error' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		$this->commit( $session );

		return new Claim( $delivery_id, $token, $attempt_no );
	}

	/**
	 * Writes the final state of a claimed attempt, if the claim still holds. Returns false
	 * when it does not: the lease expired and the row moved on, so nothing is overwritten.
	 *
	 * @param Claim          $claim   The claim.
	 * @param AttemptOutcome $outcome How the attempt ended.
	 * @throws PersistenceException When a query fails or the commit is uncertain.
	 * @throws \Throwable          Any other failure, after the transaction is rolled back.
	 */
	public function finish( Claim $claim, AttemptOutcome $outcome ): bool {
		$wpdb    = $this->wpdb;
		$now     = $this->now();
		$session = $this->session();
		if ( 0 !== Database::rows( $wpdb, $wpdb->query( 'START TRANSACTION' ) ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		try {
			$terminal = in_array( $outcome->status, DeliveryRecord::TERMINAL, true );
			$updated  = Database::rows(
				$wpdb,
				$wpdb->query(
					(string) $wpdb->prepare(
						// Absent values are written as '' or 0 and stored as NULL.
						"UPDATE %i SET status = %s, lease_token = NULL, lease_until = NULL, last_http_status = NULLIF(%d, 0), last_error_code = NULLIF(%s, ''), next_attempt_at = NULLIF(%s, ''), terminal_at = NULLIF(%s, ''), updated_at = %s WHERE id = %d AND status = %s AND lease_token = %s AND CONNECTION_ID() = %d",
						$this->table( Schema::DELIVERIES ),
						$outcome->status,
						(int) $outcome->http_status,
						(string) $outcome->error_code,
						DeliveryRecord::RETRY_WAIT === $outcome->status ? (string) $outcome->next_attempt_at : '',
						$terminal ? $now : '',
						$now,
						$claim->delivery_id,
						DeliveryRecord::SENDING,
						$claim->token,
						$session
					)
				)
			);
			if ( 1 !== $updated ) {
				$wpdb->query( 'ROLLBACK' );
				if ( ! $this->is_session( $session ) ) {
					throw new PersistenceException( 'webhook_craft_database_error' );
				}

				return false;
			}

			$this->finish_attempt( $claim->delivery_id, $claim->attempt_no, $outcome, $now, $session );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		$this->commit( $session );

		return true;
	}

	/**
	 * Moves a delivery that has not started an attempt to a terminal state without one:
	 * `cancelled` when its flow is disabled or deleted, `blocked` when its credential is gone.
	 * Returns false when it was not waiting (another worker claimed it, or it is terminal).
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $status      `cancelled` or `blocked`.
	 * @param string $error_code  Stable error code.
	 * @throws PersistenceException When the query fails or the state is not allowed.
	 */
	public function close_waiting( int $delivery_id, string $status, string $error_code ): bool {
		if ( DeliveryRecord::CANCELLED !== $status && DeliveryRecord::BLOCKED !== $status ) {
			throw new PersistenceException( 'webhook_craft_invalid_delivery_state' );
		}

		$wpdb = $this->wpdb;
		$now  = $this->now();

		return 1 === Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET status = %s, last_error_code = %s, next_attempt_at = NULL, terminal_at = %s, updated_at = %s WHERE id = %d AND status IN (%s, %s)',
					$this->table( Schema::DELIVERIES ),
					$status,
					$error_code,
					$now,
					$now,
					$delivery_id,
					self::CLAIMABLE[0],
					self::CLAIMABLE[1]
				)
			)
		);
	}

	/**
	 * Closes up to `$limit` waiting deliveries (`queued` or `retry_wait`) as `cancelled` or
	 * `blocked`, optionally only those of one credential. A delivery being sent is never
	 * touched: a claim needs a waiting status, so a closed row can no longer be claimed.
	 *
	 * @param string   $status        `cancelled` or `blocked`.
	 * @param string   $error_code    Stable error code.
	 * @param int|null $credential_id Only this credential's deliveries; null for all.
	 * @param int      $limit         Most rows closed.
	 * @return int Rows closed.
	 * @throws PersistenceException When the query fails or the state is not allowed.
	 */
	public function close_all_waiting( string $status, string $error_code, ?int $credential_id, int $limit ): int {
		if ( DeliveryRecord::CANCELLED !== $status && DeliveryRecord::BLOCKED !== $status ) {
			throw new PersistenceException( 'webhook_craft_invalid_delivery_state' );
		}

		$wpdb = $this->wpdb;
		$now  = $this->now();

		return Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET status = %s, last_error_code = %s, next_attempt_at = NULL, terminal_at = %s, updated_at = %s WHERE status IN (%s, %s) AND ( %d = 0 OR credential_id = %d ) ORDER BY id LIMIT %d',
					$this->table( Schema::DELIVERIES ),
					$status,
					$error_code,
					$now,
					$now,
					self::CLAIMABLE[0],
					self::CLAIMABLE[1],
					$credential_id ?? 0,
					$credential_id ?? 0,
					max( 1, $limit )
				)
			)
		);
	}

	/**
	 * When the oldest waiting delivery was created (UTC `Y-m-d H:i:s`), or null when none is
	 * waiting.
	 *
	 * @throws PersistenceException When the query fails.
	 */
	public function oldest_waiting(): ?string {
		$wpdb    = $this->wpdb;
		$created = Database::read(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i WHERE status IN (%s, %s)', $this->table( Schema::DELIVERIES ), self::CLAIMABLE[0], self::CLAIMABLE[1] ) )
		);

		return is_string( $created ) && '' !== $created ? $created : null;
	}

	/**
	 * Marks up to `$limit` deliveries whose lease expired as `unknown`, closing their attempt.
	 * Each is fenced on the token read, so a worker that finishes meanwhile keeps its result.
	 *
	 * @param int $limit Most rows handled.
	 * @return int Rows marked.
	 * @throws PersistenceException When a query fails or a commit is uncertain.
	 */
	public function expire_leases( int $limit ): int {
		$wpdb = $this->wpdb;
		$rows = Database::read(
			$wpdb,
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, lease_token, attempt_count FROM %i WHERE status = %s AND lease_until < %s ORDER BY lease_until, id LIMIT %d',
					$this->table( Schema::DELIVERIES ),
					DeliveryRecord::SENDING,
					$this->now(),
					max( 1, $limit )
				),
				ARRAY_A
			)
		);

		$expired = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['lease_token'] ) ) {
				continue;
			}

			$claim = new Claim( (int) $row['id'], $row['lease_token'], (int) $row['attempt_count'] );
			if ( $this->finish( $claim, new AttemptOutcome( DeliveryRecord::UNKNOWN, AttemptOutcome::LEASE_EXPIRED, null, 'webhook_craft_lease_expired' ) ) ) {
				++$expired;
			}
		}

		return $expired;
	}

	/**
	 * IDs of up to `$limit` waiting deliveries that are due, oldest due first.
	 *
	 * @param int $limit Most IDs returned.
	 * @return list<int>
	 * @throws PersistenceException When the query fails.
	 */
	public function due( int $limit ): array {
		$wpdb = $this->wpdb;
		$ids  = Database::read(
			$wpdb,
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE status IN (%s, %s) AND next_attempt_at <= %s ORDER BY next_attempt_at, id LIMIT %d',
					$this->table( Schema::DELIVERIES ),
					self::CLAIMABLE[0],
					self::CLAIMABLE[1],
					$this->now(),
					max( 1, $limit )
				)
			)
		);

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * How many waiting deliveries were due more than `$grace` seconds ago: a sign that the
	 * background jobs that send them are not running.
	 *
	 * @param int $grace Seconds a due delivery may wait before it counts.
	 * @throws PersistenceException When the query fails.
	 */
	public function overdue( int $grace ): int {
		$wpdb = $this->wpdb;

		return Database::count(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND next_attempt_at <= %s', $this->table( Schema::DELIVERIES ), self::CLAIMABLE[0], self::CLAIMABLE[1], $this->at( -$grace ) ) )
		);
	}

	/**
	 * How many live deliveries finished as `failed` or `unknown` in the last `$seconds`
	 * seconds: the ones an administrator may need to look at. Read on the terminal index.
	 *
	 * @param int $seconds Window.
	 * @throws PersistenceException When the query fails.
	 */
	public function problems_since( int $seconds ): int {
		$wpdb = $this->wpdb;

		return Database::count(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE terminal_at >= %s AND status IN (%s, %s) AND is_test = 0', $this->table( Schema::DELIVERIES ), $this->at( -$seconds ), DeliveryRecord::FAILED, DeliveryRecord::UNKNOWN ) )
		);
	}

	/**
	 * How many deliveries are waiting (`queued` or `retry_wait`), due or not.
	 *
	 * @throws PersistenceException When the query fails.
	 */
	public function waiting(): int {
		$wpdb = $this->wpdb;

		return Database::count(
			$wpdb,
			$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s)', $this->table( Schema::DELIVERIES ), self::CLAIMABLE[0], self::CLAIMABLE[1] ) )
		);
	}

	/**
	 * Closes an attempt row with its outcome.
	 *
	 * @param int            $delivery_id Delivery ID.
	 * @param int            $attempt_no  Attempt number.
	 * @param AttemptOutcome $outcome     Outcome.
	 * @param string         $now         Finish time.
	 * @param int            $session     Session the transaction runs on.
	 * @throws PersistenceException When the attempt is missing or the query fails.
	 */
	private function finish_attempt( int $delivery_id, int $attempt_no, AttemptOutcome $outcome, string $now, int $session ): void {
		$wpdb    = $this->wpdb;
		$updated = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					"UPDATE %i SET finished_at = %s, outcome = %s, http_status = NULLIF(%d, 0), duration_ms = NULLIF(%d, -1), error_code = NULLIF(%s, '') WHERE delivery_id = %d AND attempt_no = %d AND finished_at IS NULL AND CONNECTION_ID() = %d",
					$this->table( Schema::ATTEMPTS ),
					$now,
					$outcome->outcome,
					(int) $outcome->http_status,
					$outcome->duration_ms ?? -1,
					(string) $outcome->error_code,
					$delivery_id,
					$attempt_no,
					$session
				)
			)
		);
		if ( 1 !== $updated ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}
	}

	/**
	 * Commits, treating a failed commit or one replayed on another session as uncertain.
	 *
	 * @param int $session Session the transaction began on.
	 * @throws PersistenceException When the commit is uncertain.
	 */
	private function commit( int $session ): void {
		$wpdb = $this->wpdb;
		if ( false === $wpdb->query( 'COMMIT' ) || '' !== $wpdb->last_error || ! $this->is_session( $session ) ) {
			$wpdb->query( 'ROLLBACK' );

			throw new PersistenceException( 'webhook_craft_commit_uncertain' );
		}
	}

	/**
	 * The current database session.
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
	 * A table name.
	 *
	 * @param string $table Unprefixed name.
	 */
	private function table( string $table ): string {
		return $this->wpdb->prefix . $table;
	}

	/**
	 * Now, as a UTC DATETIME.
	 */
	private function now(): string {
		return $this->at( 0 );
	}

	/**
	 * A time `$seconds` from now, as a UTC DATETIME.
	 *
	 * @param int $seconds Offset.
	 */
	private function at( int $seconds ): string {
		return $this->clock->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( sprintf( '%+d seconds', $seconds ) )->format( 'Y-m-d H:i:s' );
	}
}
