<?php
/**
 * Global pause.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\System;

/**
 * An administrator's pause of all sending (ARCHITECTURE.md §11.2, §12; decision D36).
 *
 * While paused, the send gate holds every delivery: events are still captured and queued,
 * nothing is sent and nothing is cancelled. Lifting the pause is a review: the administrator
 * chooses to send or to cancel the deliveries that waited (`SendControl`). Any stored value
 * means paused, so a pause whose state cannot be read cleanly still holds.
 */
final class GlobalPause {

	public const OPTION = 'webhook_craft_paused';

	/**
	 * Whether sending is paused.
	 */
	public static function is_paused(): bool {
		return false !== get_option( self::OPTION );
	}

	/**
	 * Pauses sending.
	 *
	 * @return bool Whether the pause is in place.
	 */
	public static function pause(): bool {
		if ( ! self::is_paused() ) {
			update_option( self::OPTION, '1', true );
		}

		// A failed write leaves the cached value as it was, so this reflects what was stored.
		return self::is_paused();
	}

	/**
	 * Lifts the pause.
	 *
	 * @return bool Whether the pause is lifted.
	 */
	public static function lift(): bool {
		delete_option( self::OPTION );

		return ! self::is_paused();
	}
}
