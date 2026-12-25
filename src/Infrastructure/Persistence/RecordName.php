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

	/**
	 * A name shortened to at most a number of bytes, on a whole character.
	 *
	 * @param string $name      Valid UTF-8 name.
	 * @param int    $max_bytes Most bytes kept.
	 */
	public static function fit( string $name, int $max_bytes ): string {
		$cut = substr( $name, 0, max( 0, $max_bytes ) );

		// A cut inside a character leaves at most three bytes of it.
		$tries = 0;
		while ( $tries < 3 && '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
			++$tries;
		}

		return rtrim( $cut );
	}
}
