<?php
/**
 * Delivery watchdog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use Throwable;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;

/**
 * Repairs the queue every five minutes (ARCHITECTURE.md §11.2 step 6; ADR-0017):
 *
 * - deliveries still `sending` after their lease become `unknown`, never resent, because the
 *   worker may have died after the request left;
 * - due `queued` and `retry_wait` deliveries are scheduled again, in case their job was
 *   lost. A duplicate job is harmless: only one claim wins. While the send gate is closed
 *   (D23) they are left alone: they are held, and scheduling them would only make jobs that
 *   do nothing. They are scheduled once the gate opens.
 *
 * Both work in bounded batches; what is left waits for the next run.
 */
final class Watchdog {

	public const HOOK = 'webhook_craft_watchdog';

	public const INTERVAL = 300;

	public const BATCH = 50;

	/**
	 * Constructor.
	 *
	 * @param DeliveryQueue      $queue     Queue.
	 * @param SchedulerInterface $scheduler Scheduler.
	 * @param DispatchHealth     $health    Records failures.
	 * @param SendGateInterface  $gate      Whether the site may send; open when omitted.
	 * @param int                $batch     Rows repaired per step, 1–500 (`wp webhook-craft reconcile --limit`).
	 */
	public function __construct(
		private readonly DeliveryQueue $queue,
		private readonly SchedulerInterface $scheduler,
		private readonly DispatchHealth $health,
		private readonly ?SendGateInterface $gate = null,
		private readonly int $batch = self::BATCH
	) {
	}

	/**
	 * One pass.
	 *
	 * The stable codes of what failed are recorded in health, as always, and also returned, so
	 * a caller that is not the scheduled job (`wp webhook-craft reconcile`) can report them.
	 *
	 * @return array{expired: int, scheduled: int, errors: list<string>}
	 */
	public function run(): array {
		$expired   = 0;
		$scheduled = 0;
		$errors    = array();

		try {
			$expired = $this->queue->expire_leases( $this->size() );
		} catch ( Throwable $e ) {
			$errors[] = self::code( $e );
		}

		if ( null === $this->gate || $this->gate->allows() ) {
			try {
				foreach ( $this->queue->due( $this->size() ) as $delivery_id ) {
					if ( $this->scheduler->schedule_delivery( $delivery_id, time() ) ) {
						++$scheduled;
					} else {
						$errors[] = 'webhook_craft_schedule_failed';
					}
				}
			} catch ( Throwable $e ) {
				$errors[] = self::code( $e );
			}
		}

		foreach ( $errors as $code ) {
			$this->health->record( $code );
		}

		return array(
			'expired'   => $expired,
			'scheduled' => $scheduled,
			'errors'    => array_values( array_unique( $errors ) ),
		);
	}

	/**
	 * The batch size, kept within 1–500.
	 */
	private function size(): int {
		return max( 1, min( 500, $this->batch ) );
	}

	/**
	 * A stable code for an error.
	 *
	 * @param Throwable $error Error.
	 */
	private static function code( Throwable $error ): string {
		$message = $error->getMessage();

		return 1 === preg_match( '/^webhook_craft_[a-z0-9]+(?:_[a-z0-9]+)*\z/', $message ) ? $message : 'webhook_craft_watchdog_failed';
	}
}
