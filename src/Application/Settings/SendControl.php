<?php
/**
 * Sending controls.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Settings;

use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\System\GlobalPause;
use WPVibes\WebhookCraft\Infrastructure\System\ResumeHold;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;

/**
 * The administrator's sending controls (ARCHITECTURE.md §11.2, §12, §15; D27, D36; ADR-0020).
 *
 * - Pausing holds every delivery; nothing is cancelled.
 * - Three actions release held work: lifting the pause, acknowledging the resume hold after
 *   a reactivation, and recording the current site origin after a deliberate move. Each is a
 *   review: while deliveries are waiting, the administrator must choose to `send` them or to
 *   `cancel` them, and cancelling happens before any hold is lifted.
 * - Every check runs before anything is written, so a rejected request changes nothing
 *   (review finding F1). Then pausing is applied before any release, so a request that
 *   pauses and releases at once never opens the gate in between.
 */
final class SendControl {

	public const SEND = 'send';

	public const CANCEL = 'cancel';

	/**
	 * Waiting deliveries cancelled per query.
	 */
	public const CANCEL_BATCH = 500;

	/**
	 * Constructor.
	 *
	 * @param DeliveryQueue $queue Queue.
	 */
	public function __construct( private readonly DeliveryQueue $queue ) {
	}

	/**
	 * The current controls and what holds sending.
	 *
	 * @param bool $best_effort Whether a waiting count that cannot be read is null rather than
	 *                          an error: after a change is made, its response must not turn
	 *                          into a failure (review finding F2).
	 * @return array{paused: bool, resume_required: bool, origin: array{recorded: string|null, current: string, matches: bool}, send_gate: string|null, waiting: int|null}
	 * @throws PersistenceException When the waiting count cannot be read and it is required.
	 */
	public function state( bool $best_effort = false ): array {
		$recorded = SiteOrigin::recorded();
		$current  = SiteOrigin::current();

		return array(
			'paused'          => GlobalPause::is_paused(),
			'resume_required' => ResumeHold::is_held(),
			'origin'          => array(
				'recorded' => $recorded,
				'current'  => $current,
				'matches'  => null !== $recorded && $recorded === $current,
			),
			'send_gate'       => SiteSendGate::from_wordpress()->reason(),
			'waiting'         => $best_effort ? $this->waiting_or_null() : $this->queue->waiting(),
		);
	}

	/**
	 * The waiting count, or null when it cannot be read.
	 */
	private function waiting_or_null(): ?int {
		try {
			return $this->queue->waiting();
		} catch ( PersistenceException ) {
			return null;
		}
	}

	/**
	 * Applies a change.
	 *
	 * @param bool|null   $paused        True pauses, false lifts the pause, null leaves it.
	 * @param bool        $resume        Whether to acknowledge the resume hold.
	 * @param bool        $origin        Whether to record the current origin.
	 * @param string|null $waiting       `send` or `cancel`: what happens to waiting deliveries
	 *                                   when held work is released.
	 * @throws PersistenceException When a choice is needed (`webhook_craft_waiting_choice_required`),
	 *                              the origin cannot be recorded, a setting is not saved, or a
	 *                              query fails.
	 */
	public function apply( ?bool $paused, bool $resume, bool $origin, ?string $waiting ): void {
		// Checks first: nothing is written until the whole request is known to be acceptable.
		if ( null !== $waiting && self::SEND !== $waiting && self::CANCEL !== $waiting ) {
			throw new PersistenceException( 'webhook_craft_waiting_choice_invalid' );
		}

		if ( $origin && '' === SiteOrigin::current() ) {
			throw new PersistenceException( 'webhook_craft_origin_unavailable' );
		}

		$lift_pause  = false === $paused && GlobalPause::is_paused();
		$lift_resume = $resume && ResumeHold::is_held();
		$move_origin = $origin && SiteOrigin::recorded() !== SiteOrigin::current();
		$release     = $lift_pause || $lift_resume || $move_origin;

		if ( $release && null === $waiting && $this->queue->waiting() > 0 ) {
			throw new PersistenceException( 'webhook_craft_waiting_choice_required' );
		}

		// Then the writes: the pause before any release.
		if ( true === $paused && ! GlobalPause::pause() ) {
			throw new PersistenceException( 'webhook_craft_setting_not_saved' );
		}

		if ( ! $release ) {
			return;
		}

		if ( self::CANCEL === $waiting ) {
			do {
				$closed = $this->queue->close_all_waiting( DeliveryRecord::CANCELLED, 'webhook_craft_cancelled_on_review', null, self::CANCEL_BATCH );
			} while ( self::CANCEL_BATCH === $closed );
		}

		$saved = ( ! $move_origin || SiteOrigin::rerecord() )
			&& ( ! $lift_resume || ResumeHold::acknowledge() )
			&& ( ! $lift_pause || GlobalPause::lift() );
		if ( ! $saved ) {
			throw new PersistenceException( 'webhook_craft_setting_not_saved' );
		}
	}
}
