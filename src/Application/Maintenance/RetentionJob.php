<?php
/**
 * Retention job.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Maintenance;

use DateTimeZone;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;

/**
 * One retention pass, run on the watchdog's schedule (ARCHITECTURE.md §11.2 step 7; D67;
 * ADR-0027): first it cancels deliveries that waited longer than seven days, then it purges
 * one batch of finished replay families past the retention setting.
 *
 * - It runs whether or not sending is allowed: it only ends or removes local work, and never
 *   sends. So a site paused for two weeks does not send week-old notifications on resume.
 * - The purge continues where the last pass stopped (`CURSOR_OPTION`), so families kept
 *   because of a recent replay do not hold back the ones after them.
 * - Each pass records its time, how many deliveries it purged, the running count of
 *   cancelled waiting deliveries, and the families too large to purge automatically found
 *   in the last whole cycle, for health. Only counts are kept, never IDs or content.
 */
final class RetentionJob {

	/**
	 * Deliveries changed or deleted per pass, for each step.
	 */
	public const BATCH = 200;

	public const HEALTH_OPTION = 'webhook_craft_retention_health';

	/**
	 * Where the purge continues, and the families too large to purge met so far in this cycle.
	 */
	public const CURSOR_OPTION = 'webhook_craft_retention_cursor';

	/**
	 * Constructor.
	 *
	 * @param DeliveryRetention $retention Retention store.
	 * @param ClockInterface    $clock     Clock.
	 */
	public function __construct(
		private readonly DeliveryRetention $retention,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Runs one pass.
	 *
	 * @return array{waiting_expired: int, purged: int}
	 * @throws \WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException When a query fails.
	 */
	public function run(): array {
		$expired = $this->retention->expire_waiting( self::BATCH );
		$cursor  = self::cursor();
		$pass    = $this->retention->purge( DataSettings::retention_days(), self::BATCH, $cursor['after'] );
		$purged  = $pass['purged'];

		// Families too large to purge are counted over one whole cycle through the roots, and
		// reported when the cycle ends, so each is counted once.
		$found = $cursor['too_large'] + $pass['too_large'];
		update_option(
			self::CURSOR_OPTION,
			array(
				'after'     => $pass['after'],
				'too_large' => $pass['wrapped'] ? 0 : $found,
			),
			false
		);

		$health = self::health();
		$now    = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		update_option(
			self::HEALTH_OPTION,
			array(
				'last_run_at'     => $now,
				'last_purged'     => $purged,
				'waiting_expired' => $health['waiting_expired'] + $expired,
				'last_expired_at' => $expired > 0 ? $now : $health['last_expired_at'],
				'too_large'       => $pass['wrapped'] ? $found : $health['too_large'],
			),
			false
		);

		return array(
			'waiting_expired' => $expired,
			'purged'          => $purged,
		);
	}

	/**
	 * What the last passes did.
	 *
	 * @return array{last_run_at: string|null, last_purged: int, waiting_expired: int, last_expired_at: string|null, too_large: int}
	 */
	public static function health(): array {
		$stored = get_option( self::HEALTH_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'last_run_at'     => isset( $stored['last_run_at'] ) && is_string( $stored['last_run_at'] ) ? $stored['last_run_at'] : null,
			'last_purged'     => isset( $stored['last_purged'] ) && is_int( $stored['last_purged'] ) ? $stored['last_purged'] : 0,
			'waiting_expired' => isset( $stored['waiting_expired'] ) && is_int( $stored['waiting_expired'] ) ? $stored['waiting_expired'] : 0,
			'last_expired_at' => isset( $stored['last_expired_at'] ) && is_string( $stored['last_expired_at'] ) ? $stored['last_expired_at'] : null,
			'too_large'       => isset( $stored['too_large'] ) && is_int( $stored['too_large'] ) ? $stored['too_large'] : 0,
		);
	}

	/**
	 * Where the purge continues; the start when nothing valid is stored.
	 *
	 * @return array{after: array{string,int}, too_large: int}
	 */
	private static function cursor(): array {
		$stored = get_option( self::CURSOR_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$after  = $stored['after'] ?? null;

		return array(
			'after'     => is_array( $after ) && isset( $after[0], $after[1] ) && is_string( $after[0] ) && is_int( $after[1] ) ? array( $after[0], $after[1] ) : DeliveryRetention::START,
			'too_large' => isset( $stored['too_large'] ) && is_int( $stored['too_large'] ) ? $stored['too_large'] : 0,
		);
	}
}
