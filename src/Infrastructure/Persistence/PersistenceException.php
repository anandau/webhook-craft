<?php
/**
 * Persistence failure.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

use RuntimeException;

/**
 * A persistence failure. The message is always a stable `webhook_craft_*` code; it never
 * carries SQL, database error text, record content or secrets.
 */
final class PersistenceException extends RuntimeException {

	/**
	 * An exception for a code passed through from a validator. Anything that is not a
	 * `webhook_craft_*` code becomes `webhook_craft_database_error`, so no other text can
	 * reach the message (the pattern of decision D5).
	 *
	 * @param string $code Stable code.
	 */
	public static function because( string $code ): self {
		return new self( 1 === preg_match( '/^webhook_craft_[a-z0-9_]{1,80}$/D', $code ) ? $code : 'webhook_craft_database_error' );
	}

	/**
	 * Throws because().
	 *
	 * @param string $code Stable code.
	 * @throws self Always.
	 */
	public static function raise( string $code ): never {
		$failure = self::because( $code );
		throw $failure;
	}
}
