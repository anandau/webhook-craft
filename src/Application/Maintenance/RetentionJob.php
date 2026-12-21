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
 * - Each pass records its time, how many deliveries it purged, and the running count of
 *   cancelled waiting deliveries, for health. Only counts are kept, never IDs or content.
 */
final class RetentionJob {

	/**
	 * Deliveries changed or deleted per pass, for each step.
	 */
	public const BATCH = 200;

	public const HEALTH_OPTION = 'webhook_craft_retention_health';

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
		$purged  = $this->retention->purge( DataSettings::retention_days(), self::BATCH );

		$health = self::health();
		$now    = $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		update_option(
			self::HEALTH_OPTION,
			array(
				'last_run_at'     => $now,
				'last_purged'     => $purged,
				'waiting_expired' => $health['waiting_expired'] + $expired,
				'last_expired_at' => $expired > 0 ? $now : $health['last_expired_at'],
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
	 * @return array{last_run_at: string|null, last_purged: int, waiting_expired: int, last_expired_at: string|null}
	 */
	public static function health(): array {
		$stored = get_option( self::HEALTH_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'last_run_at'     => isset( $stored['last_run_at'] ) && is_string( $stored['last_run_at'] ) ? $stored['last_run_at'] : null,
			'last_purged'     => isset( $stored['last_purged'] ) && is_int( $stored['last_purged'] ) ? $stored['last_purged'] : 0,
			'waiting_expired' => isset( $stored['waiting_expired'] ) && is_int( $stored['waiting_expired'] ) ? $stored['waiting_expired'] : 0,
			'last_expired_at' => isset( $stored['last_expired_at'] ) && is_string( $stored['last_expired_at'] ) ? $stored['last_expired_at'] : null,
		);
	}
}
