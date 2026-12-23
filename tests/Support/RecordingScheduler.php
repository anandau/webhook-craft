<?php
/**
 * Recording scheduler.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;

/**
 * Records what would be scheduled.
 */
final class RecordingScheduler implements SchedulerInterface {

	/**
	 * Deliveries scheduled, as delivery ID and time.
	 *
	 * @var list<array{int, int}>
	 */
	public array $deliveries = array();

	/**
	 * Recurring jobs present, by hook, with their interval.
	 *
	 * @var array<string, int>
	 */
	public array $recurring = array();

	/**
	 * Jobs asked to run as soon as possible, by hook, with how many times they were asked.
	 *
	 * @var array<string, int>
	 */
	public array $soon = array();

	/**
	 * Constructor.
	 *
	 * @param bool $works Whether scheduling succeeds.
	 */
	public function __construct( public bool $works = true ) {
	}

	/**
	 * Records a delivery.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @param int $timestamp   Unix time.
	 */
	public function schedule_delivery( int $delivery_id, int $timestamp ): bool {
		if ( $this->works ) {
			$this->deliveries[] = array( $delivery_id, $timestamp );
		}

		return $this->works;
	}

	/**
	 * Records a recurring job.
	 *
	 * @param string $hook     Hook.
	 * @param int    $interval Interval.
	 */
	public function ensure_recurring( string $hook, int $interval ): bool {
		if ( $this->works ) {
			$this->recurring[ $hook ] = $interval;
		}

		return $this->works;
	}

	/**
	 * Records a job asked to run soon.
	 *
	 * @param string $hook Hook.
	 */
	public function ensure_soon( string $hook ): bool {
		if ( $this->works ) {
			$this->soon[ $hook ] = ( $this->soon[ $hook ] ?? 0 ) + 1;
		}

		return $this->works;
	}

	/**
	 * Removes a recurring job.
	 *
	 * @param string $hook Hook.
	 */
	public function cancel_recurring( string $hook ): bool {
		if ( $this->works ) {
			unset( $this->recurring[ $hook ] );
		}

		return $this->works;
	}
}
