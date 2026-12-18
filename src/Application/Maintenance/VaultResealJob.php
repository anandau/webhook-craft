<?php
/**
 * Background re-encryption.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Maintenance;

use Throwable;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;

/**
 * Runs key rotation in the background (ADR-0015 §2, decision D13; ADR-0017).
 *
 * While both keys are configured and ready, a recurring job reseals one bounded batch per
 * run, resuming from the cursor stored in a non-autoloaded option. When a scan completes
 * with nothing left pending, the job records the key pair as done and removes itself and
 * its cursor; the previous key can then be retired. A pair recorded as done is not scheduled
 * again; a new key pair, or the same pair configured again after the previous key was
 * removed, starts a new rotation. Without a ready previous key there is nothing it can
 * decrypt, so it does not run.
 *
 * Failures are recorded in health with a stable code, never thrown and never with record
 * content: a record that could not be resealed (it stays pending and is retried on the next
 * scan), and a job that could not be scheduled or removed.
 */
final class VaultResealJob {

	public const HOOK = 'webhook_craft_vault_reseal';

	public const INTERVAL = 300;

	public const BATCH = 100;

	public const CURSOR_OPTION = 'webhook_craft_reseal_cursor';

	/**
	 * The key pair whose rotation completed, as `current:previous` public key IDs.
	 */
	public const COMPLETE_OPTION = 'webhook_craft_reseal_complete';

	/**
	 * Constructor.
	 *
	 * @param VaultRotation      $rotation  Rotation.
	 * @param MasterKeyring      $keyring   Configured keys.
	 * @param SchedulerInterface $scheduler Scheduler.
	 * @param DispatchHealth     $health    Records failures.
	 */
	public function __construct(
		private readonly VaultRotation $rotation,
		private readonly MasterKeyring $keyring,
		private readonly SchedulerInterface $scheduler,
		private readonly DispatchHealth $health
	) {
	}

	/**
	 * Schedules the job while a rotation is in progress, and removes it otherwise.
	 */
	public function sync(): void {
		$pair = $this->pair();
		if ( null === $pair && false !== get_option( self::COMPLETE_OPTION ) ) {
			delete_option( self::COMPLETE_OPTION );
		}

		if ( null !== $pair && ! $this->completed( $pair ) ) {
			if ( ! $this->scheduler->ensure_recurring( self::HOOK, self::INTERVAL ) ) {
				$this->health->record( 'webhook_craft_schedule_failed' );
			}

			return;
		}

		$this->cancel();
	}

	/**
	 * Reseals one batch.
	 *
	 * @return array{resealed: int, failed: int, skipped: int, complete: bool}|null Null when no rotation is in progress.
	 */
	public function run(): ?array {
		$pair = $this->pair();
		if ( null === $pair || $this->completed( $pair ) ) {
			$this->cancel();

			return null;
		}

		try {
			$batch = $this->rotation->reseal_batch( self::BATCH, self::cursor() );
			if ( $batch['failed'] > 0 ) {
				$this->health->record( 'webhook_craft_reseal_record_failed' );
			}

			if ( ! $batch['complete'] ) {
				update_option( self::CURSOR_OPTION, $batch['cursor'], false );
			} else {
				// A finished scan starts again from the beginning: records that failed stay
				// pending and are retried.
				delete_option( self::CURSOR_OPTION );
				$pending = $this->rotation->pending();
				if ( null !== $pending && 0 === array_sum( $pending ) ) {
					update_option( self::COMPLETE_OPTION, $pair, false );
					$this->cancel();
				}
			}

			return array(
				'resealed' => $batch['resealed'],
				'failed'   => $batch['failed'],
				'skipped'  => $batch['skipped'],
				'complete' => $batch['complete'],
			);
		} catch ( Throwable $e ) {
			$message = $e->getMessage();
			$this->health->record( 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $message ) ? $message : 'webhook_craft_reseal_failed' );

			return null;
		}
	}

	/**
	 * The key pair being rotated, as `current:previous` public key IDs, or null when the
	 * current and a distinct previous key are not both ready.
	 */
	private function pair(): ?string {
		$current  = $this->keyring->current_id();
		$previous = $this->keyring->previous_id();
		if ( null === $current || null === $previous || $current === $previous ) {
			return null;
		}

		return $current . ':' . $previous;
	}

	/**
	 * Whether the rotation of a key pair already completed.
	 *
	 * @param string $pair Key pair.
	 */
	private function completed( string $pair ): bool {
		return get_option( self::COMPLETE_OPTION ) === $pair;
	}

	/**
	 * Removes the job, recording a failure.
	 */
	private function cancel(): void {
		if ( ! $this->scheduler->cancel_recurring( self::HOOK ) ) {
			$this->health->record( 'webhook_craft_unschedule_failed' );
		}
	}

	/**
	 * The stored cursor.
	 *
	 * @return array<string, int>
	 */
	private static function cursor(): array {
		$stored = get_option( self::CURSOR_OPTION, array() );
		$cursor = array();
		foreach ( is_array( $stored ) ? $stored : array() as $name => $after ) {
			if ( is_string( $name ) && is_int( $after ) && $after >= 0 ) {
				$cursor[ $name ] = $after;
			}
		}

		return $cursor;
	}
}
