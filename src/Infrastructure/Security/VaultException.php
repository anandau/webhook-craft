<?php
/**
 * Vault failure.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Security;

use RuntimeException;

/**
 * A vault failure. The message is always one of the stable `webhook_craft_vault_*` codes
 * below: it never carries key material, plaintext, ciphertext or the record's context.
 */
final class VaultException extends RuntimeException {

	public const UNAVAILABLE    = 'webhook_craft_vault_unavailable';
	public const MALFORMED      = 'webhook_craft_vault_malformed';
	public const KEY_UNKNOWN    = 'webhook_craft_vault_key_unknown';
	public const DECRYPT_FAILED = 'webhook_craft_vault_decrypt_failed';

	/**
	 * Throws one of the codes above.
	 *
	 * @param string $code One of the class constants.
	 * @throws self Always.
	 */
	public static function raise( string $code ): never {
		$failure = new self( $code );
		throw $failure;
	}
}
