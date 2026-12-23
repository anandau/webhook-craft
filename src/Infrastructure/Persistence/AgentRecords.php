<?php
/**
 * Agent call audit and quota.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * The agent audit table and the per-user quota (docs/PHASE_6_PLAN.md D81; ADR-0029).
 *
 * - **Audit:** one row per agent call that reaches plugin code, with the user, the ability,
 *   the outcome code, the target ID when there is one, and the time. Never the input or the
 *   output. Rows older than the retention setting are purged.
 * - **Quota:** one row per user and calendar minute (UTC). charge() counts a call with one
 *   statement, `INSERT … ON DUPLICATE KEY UPDATE calls = LAST_INSERT_ID(calls + 1)`, and reads
 *   the call's number back on the same connection. The database serializes concurrent calls on
 *   the row, so none is lost, and no cache is involved, so a cache flush cannot reset a count.
 *   Rows from earlier minutes are purged after QUOTA_KEEP_SECONDS.
 */
final class AgentRecords {

	/**
	 * Calls one user may make in one calendar minute.
	 */
	public const LIMIT_PER_MINUTE = 60;

	/**
	 * How long quota rows of past minutes are kept.
	 */
	public const QUOTA_KEEP_SECONDS = 600;

	/**
	 * The outcome recorded for a call that ran.
	 */
	public const OK = 'ok';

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
	 * Counts one call by a user in the current minute.
	 *
	 * @param int $user_id User.
	 * @return int The call's number within the minute, from 1.
	 * @throws PersistenceException When the count cannot be written or read.
	 */
	public function charge( int $user_id ): int {
		$wpdb = $this->wpdb;
		$now  = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) );

		Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'INSERT INTO %i (user_id, window_start, calls) VALUES (%d, %s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE calls = LAST_INSERT_ID(calls + 1)',
					$this->table( Schema::AGENT_QUOTA ),
					$user_id,
					$now->format( 'Y-m-d H:i:00' )
				)
			)
		);

		$number = Database::count( $wpdb, $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) );
		if ( $number < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return $number;
	}

	/**
	 * Records one call.
	 *
	 * @param int      $user_id User; 0 when logged out.
	 * @param string   $ability Ability name.
	 * @param string   $outcome `ok`, or the stable code of the refusal or failure.
	 * @param int|null $target  Target object ID, when the ability has one.
	 * @throws PersistenceException When the row cannot be written.
	 */
	public function audit( int $user_id, string $ability, string $outcome, ?int $target = null ): void {
		$wpdb = $this->wpdb;
		$rows = Database::rows(
			$wpdb,
			$wpdb->insert(
				$this->table( Schema::AGENT_AUDIT ),
				array(
					'user_id'    => max( 0, $user_id ),
					'ability'    => substr( $ability, 0, 100 ),
					'outcome'    => substr( $outcome, 0, 100 ),
					'target_id'  => $target,
					'created_at' => $this->at( 0 ),
				),
				// wpdb writes a null value as NULL whatever its format.
				array( '%d', '%s', '%s', '%d', '%s' )
			)
		);
		if ( 1 !== $rows ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}
	}

	/**
	 * Calls recorded in the last 24 hours, and how many of them were refused or failed.
	 *
	 * @return array{calls: int, refused: int}
	 * @throws PersistenceException When the read fails.
	 */
	public function last_day(): array {
		$wpdb = $this->wpdb;
		$row  = Database::read(
			$wpdb,
			$wpdb->get_row(
				(string) $wpdb->prepare(
					'SELECT COUNT(*) AS calls, COALESCE(SUM(outcome <> %s), 0) AS refused FROM %i WHERE created_at >= %s',
					self::OK,
					$this->table( Schema::AGENT_AUDIT ),
					$this->at( -DAY_IN_SECONDS )
				),
				ARRAY_A
			)
		);
		if ( ! is_array( $row ) ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		return array(
			'calls'   => self::number( $row['calls'] ?? null ),
			'refused' => self::number( $row['refused'] ?? null ),
		);
	}

	/**
	 * Deletes audit rows older than the retention period and quota rows of past minutes.
	 *
	 * @param int $days  Retention period in days.
	 * @param int $limit Most rows deleted from each table.
	 * @return array{audit: int, quota: int} Rows deleted from each table.
	 * @throws PersistenceException When a delete fails.
	 */
	public function purge( int $days, int $limit ): array {
		$wpdb    = $this->wpdb;
		$deleted = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'DELETE FROM %i WHERE created_at < %s ORDER BY created_at LIMIT %d',
					$this->table( Schema::AGENT_AUDIT ),
					$this->at( -max( 1, $days ) * DAY_IN_SECONDS ),
					max( 1, $limit )
				)
			)
		);

		$quota = Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'DELETE FROM %i WHERE window_start < %s ORDER BY window_start LIMIT %d',
					$this->table( Schema::AGENT_QUOTA ),
					$this->at( -self::QUOTA_KEEP_SECONDS ),
					max( 1, $limit )
				)
			)
		);

		return array(
			'audit' => $deleted,
			'quota' => $quota,
		);
	}

	/**
	 * A UTC time relative to now, as stored.
	 *
	 * @param int $seconds Offset from now.
	 */
	private function at( int $seconds ): string {
		$now = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) );

		return ( 0 === $seconds ? $now : $now->modify( sprintf( '%+d seconds', $seconds ) ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A count read from a row.
	 *
	 * @param mixed $value Value.
	 * @throws PersistenceException When it is not a non-negative integer.
	 */
	private static function number( mixed $value ): int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,17})$/D', $value ) ) {
			return (int) $value;
		}

		throw new PersistenceException( 'webhook_craft_database_error' );
	}

	/**
	 * A plugin table's full name.
	 *
	 * @param string $table Table constant.
	 */
	private function table( string $table ): string {
		return $this->wpdb->prefix . $table;
	}
}
