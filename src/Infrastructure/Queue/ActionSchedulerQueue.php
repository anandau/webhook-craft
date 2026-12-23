<?php
/**
 * Action Scheduler adapter.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Queue;

use Throwable;
use WPVibes\WebhookCraft\Application\Execution\DeliveryWorker;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;

/**
 * Background jobs through Action Scheduler (decisions D12 and D24; ADR-0017), in group
 * `webhook_craft`.
 *
 * The plugin bundles Action Scheduler 3.9; when several plugins bundle it, the newest copy
 * runs, so only its stable `as_*` functions are used, and not its "unique" option, whose
 * meaning changed in 4.0. It is used only after `action_scheduler_init`; before that, or if
 * it fails, nothing is scheduled and false is returned.
 */
final class ActionSchedulerQueue implements SchedulerInterface {

	/**
	 * Schedules an attempt of a delivery.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @param int $timestamp   Unix time.
	 */
	public function schedule_delivery( int $delivery_id, int $timestamp ): bool {
		if ( ! self::ready() || $delivery_id < 1 ) {
			return false;
		}

		try {
			return as_schedule_single_action( $timestamp, DeliveryWorker::HOOK, array( $delivery_id ), self::GROUP ) > 0;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Makes sure a recurring job exists.
	 *
	 * @param string $hook     Hook.
	 * @param int    $interval Interval in seconds.
	 */
	public function ensure_recurring( string $hook, int $interval ): bool {
		if ( ! self::ready() ) {
			return false;
		}

		try {
			if ( false !== as_next_scheduled_action( $hook, array(), self::GROUP ) ) {
				return true;
			}

			return as_schedule_recurring_action( time(), max( 60, $interval ), $hook, array(), self::GROUP ) > 0;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Makes sure one job is waiting to run as soon as possible. A job that is running does not
	 * count, so a job can ask for its own continuation.
	 *
	 * @param string $hook Hook.
	 */
	public function ensure_soon( string $hook ): bool {
		if ( ! self::ready() ) {
			return false;
		}

		try {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'args'     => array(),
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
			if ( is_array( $waiting ) && array() !== $waiting ) {
				return true;
			}

			return as_enqueue_async_action( $hook, array(), self::GROUP ) > 0;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Removes a recurring job.
	 *
	 * @param string $hook Hook.
	 */
	public function cancel_recurring( string $hook ): bool {
		if ( ! self::ready() ) {
			return false;
		}

		try {
			as_unschedule_all_actions( $hook, array(), self::GROUP );

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Cancels every pending action in the plugin's group, and only those: deliveries,
	 * the watchdog and key rotation. Other plugins' actions, and the outbox, are untouched.
	 */
	public function cancel_all(): bool {
		if ( ! self::ready() ) {
			return false;
		}

		try {
			as_unschedule_all_actions( '', array(), self::GROUP );

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether Action Scheduler has initialised.
	 */
	private static function ready(): bool {
		return did_action( 'action_scheduler_init' ) > 0 && function_exists( 'as_schedule_single_action' );
	}
}
