<?php
/**
 * Record names.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Validates the display names of flows and credentials: trimmed, valid UTF-8, no control
 * characters, 1–191 bytes (so it fits a `varchar(191)` column in any charset).
 */
final class RecordName {

	public const MAX_BYTES = 191;

	/**
	 * The trimmed name.
	 *
	 * @param string $name Name as entered.
	 * @throws PersistenceException When it is not a valid name.
	 */
	public static function normalize( string $name ): string {
		$name = trim( $name );

		if ( '' === $name || strlen( $name ) > self::MAX_BYTES || 1 !== preg_match( '/^[^\p{Cc}]+$/Du', $name ) ) {
			throw new PersistenceException( 'webhook_craft_name_invalid' );
		}

		return $name;
	}
}
