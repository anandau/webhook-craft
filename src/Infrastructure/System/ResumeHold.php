<?php
/**
 * The resume hold after reactivation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\System;

use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * Work left waiting from before a deactivation is not resent without an acknowledgement
 * (ARCHITECTURE.md §15; ADR-0018 §3; review finding F3).
 *
 * Activation places an unverified hold before anything else. The hold is lifted only when
 * the queue is shown to be empty, on a current schema. When deliveries are waiting it becomes
 * a required acknowledgement, which only an operator lifts. Each boot on a current schema
 * settles a hold that is still unverified, so a migration that failed during activation
 * cannot skip the check. A hold whose state cannot be written stays in its stronger state:
 * any stored value holds deliveries (`SiteSendGate`).
 */
final class ResumeHold {

	public const OPTION = SiteSendGate::RESUME_OPTION;

	/**
	 * Placed at activation; lifted only when no delivery is waiting.
	 */
	public const UNVERIFIED = 'unverified';

	/**
	 * Deliveries were waiting; an operator acknowledges before any is sent.
	 */
	public const REQUIRED = 'required';

	/**
	 * Places an unverified hold, unless one is already in place, and confirms it was stored.
	 *
	 * @return bool Whether a hold is in place.
	 */
	public static function place(): bool {
		if ( false === get_option( self::OPTION ) ) {
			update_option( self::OPTION, self::UNVERIFIED, true );
		}

		// A failed write leaves the cached value as it was, so this reflects what was stored.
		return false !== get_option( self::OPTION );
	}

	/**
	 * Whether a hold is in place, verified or not.
	 */
	public static function is_held(): bool {
		return false !== get_option( self::OPTION );
	}

	/**
	 * Lifts the hold after an administrator's review of the waiting deliveries
	 * (`SendControl`).
	 *
	 * @return bool Whether the hold is lifted.
	 */
	public static function acknowledge(): bool {
		delete_option( self::OPTION );

		return ! self::is_held();
	}

	/**
	 * Settles an unverified hold: lifts it when no delivery is waiting, and requires an
	 * acknowledgement when one is. Anything else leaves it unverified, and so held.
	 *
	 * @param string        $schema_status The migrator's status.
	 * @param DeliveryQueue $queue         Queue.
	 */
	public static function settle( string $schema_status, DeliveryQueue $queue ): void {
		if ( self::UNVERIFIED !== get_option( self::OPTION ) || Migrator::CURRENT !== $schema_status ) {
			return;
		}

		try {
			$waiting = $queue->waiting();
		} catch ( PersistenceException ) {
			return;
		}

		if ( $waiting > 0 ) {
			update_option( self::OPTION, self::REQUIRED, true );

			return;
		}

		delete_option( self::OPTION );
	}
}
