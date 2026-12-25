<?php
/**
 * AI request log and hourly limit.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;

/**
 * One row per AI assistant request (D96; ADR-0032 §6): the user, the target, the flow when
 * there is one, the outcome, the provider and model, and the token counts. Never the request
 * text, the context sent, or the reply.
 *
 * The hourly limit counts these rows. reserve() writes the row first and then counts the
 * user's rows of the last hour, its own included, so two requests at the same moment can
 * both be refused but never both pass the limit. A refused request is recorded with the
 * quota outcome and does not count toward the limit. Rows older than the retention setting
 * are purged.
 */
final class AiRequests {

	/**
	 * Requests one user may make in any hour.
	 */
	public const LIMIT_PER_HOUR = 10;

	/**
	 * The outcome of a request that is still running.
	 */
	public const PENDING = 'pending';

	/**
	 * The outcome of a request that gave a proposal.
	 */
	public const OK = 'ok';

	/**
	 * The outcome of a request refused by the limit.
	 */
	public const QUOTA = 'webhook_craft_ai_quota_reached';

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
	 * Records the start of a request, if the user is within the limit.
	 *
	 * @param int      $user_id User.
	 * @param string   $target  `new_flow`, `existing_draft` or `field_chain`.
	 * @param int|null $flow_id Flow, when there is one.
	 * @return int|null The row's ID, or null when the limit is reached (the row is kept as refused).
	 * @throws PersistenceException When the row cannot be written or the count read.
	 */
	public function reserve( int $user_id, string $target, ?int $flow_id ): ?int {
		$wpdb = $this->wpdb;
		$rows = Database::rows(
			$wpdb,
			$wpdb->insert(
				$this->table(),
				array(
					'user_id'           => max( 0, $user_id ),
					'target'            => substr( $target, 0, 20 ),
					'flow_id'           => $flow_id,
					'outcome'           => self::PENDING,
					'provider'          => '',
					'model'             => '',
					'prompt_tokens'     => 0,
					'completion_tokens' => 0,
					'created_at'        => $this->at( 0 ),
				),
				// wpdb writes a null value as NULL whatever its format.
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s' )
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( 1 !== $rows || $id < 1 ) {
			throw new PersistenceException( 'webhook_craft_database_error' );
		}

		$count = Database::count(
			$wpdb,
			$wpdb->get_var(
				(string) $wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE user_id = %d AND created_at > %s AND outcome <> %s',
					$this->table(),
					max( 0, $user_id ),
					$this->at( -HOUR_IN_SECONDS ),
					self::QUOTA
				)
			)
		);

		if ( $count > self::LIMIT_PER_HOUR ) {
			$this->finish( $id, self::QUOTA );

			return null;
		}

		return $id;
	}

	/**
	 * Records how a request ended.
	 *
	 * @param int    $id                Row ID from reserve().
	 * @param string $outcome           `ok`, or the stable failure code.
	 * @param string $provider          Provider ID, or empty when none answered.
	 * @param string $model             Model ID, or empty.
	 * @param int    $prompt_tokens     Input tokens of all calls.
	 * @param int    $completion_tokens Output tokens of all calls.
	 * @throws PersistenceException When the row cannot be written.
	 */
	public function finish( int $id, string $outcome, string $provider = '', string $model = '', int $prompt_tokens = 0, int $completion_tokens = 0 ): void {
		$wpdb = $this->wpdb;
		Database::rows(
			$wpdb,
			$wpdb->update(
				$this->table(),
				array(
					'outcome'           => substr( $outcome, 0, 100 ),
					'provider'          => substr( $provider, 0, 100 ),
					'model'             => substr( $model, 0, 191 ),
					'prompt_tokens'     => min( 4294967295, max( 0, $prompt_tokens ) ),
					'completion_tokens' => min( 4294967295, max( 0, $completion_tokens ) ),
				),
				array( 'id' => $id ),
				array( '%s', '%s', '%s', '%d', '%d' ),
				array( '%d' )
			)
		);
	}

	/**
	 * Deletes rows older than the retention period.
	 *
	 * @param int $days  Retention period in days.
	 * @param int $limit Most rows deleted.
	 * @return int Rows deleted.
	 * @throws PersistenceException When the delete fails.
	 */
	public function purge( int $days, int $limit ): int {
		$wpdb = $this->wpdb;

		return Database::rows(
			$wpdb,
			$wpdb->query(
				(string) $wpdb->prepare(
					'DELETE FROM %i WHERE created_at < %s ORDER BY created_at LIMIT %d',
					$this->table(),
					$this->at( -max( 1, $days ) * DAY_IN_SECONDS ),
					max( 1, $limit )
				)
			)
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
	 * The table's full name.
	 */
	private function table(): string {
		return $this->wpdb->prefix . Schema::AI_REQUESTS;
	}
}
