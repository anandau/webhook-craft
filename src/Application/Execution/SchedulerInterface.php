<?php
/**
 * Scheduler contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * Background jobs (ARCHITECTURE.md §11.2 step 3; ADR-0017). A job carries only a numeric
 * delivery ID, never a payload, URL, credential or personal data. Scheduling is a hint: the
 * outbox row is the source of truth, a duplicate job is harmless (claims are atomic), and a
 * missing one is repaired by the watchdog. So these methods report failure, never throw.
 */
interface SchedulerInterface {

	public const GROUP = 'webhook_craft';

	/**
	 * Schedules an attempt of a delivery at a time; false when it could not be scheduled.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @param int $timestamp   Unix time.
	 */
	public function schedule_delivery( int $delivery_id, int $timestamp ): bool;

	/**
	 * Makes sure a recurring job without arguments exists; false when it could not.
	 *
	 * @param string $hook     Hook.
	 * @param int    $interval Interval in seconds.
	 */
	public function ensure_recurring( string $hook, int $interval ): bool;

	/**
	 * Removes a recurring job; false when it could not.
	 *
	 * @param string $hook Hook.
	 */
	public function cancel_recurring( string $hook ): bool;

	/**
	 * Makes sure one job without arguments is waiting to run as soon as possible; false when
	 * it could not. A job already waiting is enough.
	 *
	 * @param string $hook Hook.
	 */
	public function ensure_soon( string $hook ): bool;
}
