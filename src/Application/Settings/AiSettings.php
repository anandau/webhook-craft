<?php
/**
 * AI assistant switch.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Settings;

use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * The AI assistant's switch in Settings (D94; ADR-0032 §1). Off by default: only the stored
 * value `'1'` turns it on.
 */
final class AiSettings {

	/**
	 * Option name.
	 */
	public const OPTION = 'webhook_craft_ai_assistant';

	/**
	 * Whether an administrator switched the assistant on.
	 */
	public static function enabled(): bool {
		return '1' === get_option( self::OPTION, '0' );
	}

	/**
	 * Saves the switch.
	 *
	 * @param bool|null $on New value; null changes nothing.
	 * @throws PersistenceException When the value was not saved.
	 */
	public static function save( ?bool $on ): void {
		if ( null === $on || self::enabled() === $on ) {
			return;
		}

		update_option( self::OPTION, $on ? '1' : '0', false );
		if ( self::enabled() !== $on ) {
			throw new PersistenceException( 'webhook_craft_setting_not_saved' );
		}
	}
}
