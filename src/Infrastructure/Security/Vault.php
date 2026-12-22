<?php
/**
 * Encrypted vault.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Security;

use SodiumException;

/**
 * Authenticated encryption for every secret the plugin stores (ARCHITECTURE.md §11, §12;
 * ADR-0015): destination definitions, drafts, request plans and credentials.
 *
 * Format: `wcv1.<key id>.<base64url(nonce || ciphertext)>`.
 *
 * - XChaCha20-Poly1305 (IETF) with a random 24-byte nonce for every record, through the
 *   sodium API. WordPress bundles sodium_compat, so it works without the extension.
 * - Context binding: the associated data is the format, the key ID and the caller's context
 *   (for example `credential:<uuid>:secret`). A ciphertext copied to another record, column
 *   or key ID fails to decrypt.
 * - Fails closed: no ready key, an unknown key ID, a malformed value and a failed
 *   authentication are each a `VaultException` with a stable code and no content.
 */
final class Vault {

	private const PREFIX = 'wcv1';

	/**
	 * Constructor.
	 *
	 * @param MasterKeyring $keyring Keys.
	 */
	public function __construct( private readonly MasterKeyring $keyring ) {
	}

	/**
	 * Whether new records can be encrypted.
	 */
	public function is_ready(): bool {
		return $this->keyring->is_ready();
	}

	/**
	 * ID of the key new records are encrypted with, or null when none is ready.
	 */
	public function current_key_id(): ?string {
		return $this->keyring->current_id();
	}

	/**
	 * Encrypts with the current key.
	 *
	 * @param string $plaintext Plaintext.
	 * @param string $context   Record context, bound to the ciphertext.
	 * @throws VaultException When no current key is ready.
	 */
	public function encrypt( string $plaintext, string $context ): string {
		$id  = $this->keyring->current_id();
		$key = null === $id ? null : $this->keyring->key( $id );
		if ( null === $id || null === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::UNAVAILABLE );
		}

		$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, self::associated_data( $id, $context ), $nonce, $key );

		return self::PREFIX . '.' . $id . '.' . sodium_bin2base64( $nonce . $ciphertext, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	}

	/**
	 * Decrypts with whichever configured key encrypted the value.
	 *
	 * @param string $sealed  Value produced by encrypt().
	 * @param string $context The context it was encrypted with.
	 * @throws VaultException When the value is malformed, its key is not configured, or it fails authentication.
	 */
	public function decrypt( string $sealed, string $context ): string {
		[ $id, $payload ] = self::parse( $sealed );

		$key = $this->keyring->key( $id );
		if ( null === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::KEY_UNKNOWN );
		}

		$nonce      = substr( $payload, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$ciphertext = substr( $payload, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );

		try {
			$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, self::associated_data( $id, $context ), $nonce, $key );
		} catch ( SodiumException ) {
			$plaintext = false;
		}

		if ( ! is_string( $plaintext ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::DECRYPT_FAILED );
		}

		return $plaintext;
	}

	/**
	 * Whether a value is encrypted with the current key. False when no key is ready.
	 *
	 * @param string $sealed Encrypted value.
	 */
	public function is_current( string $sealed ): bool {
		$id = $this->keyring->current_id();

		return null !== $id && str_starts_with( $sealed, self::key_prefix( $id ) );
	}

	/**
	 * Re-encrypts a value with the current key, for rotation.
	 *
	 * @param string $sealed  Encrypted value.
	 * @param string $context Its context.
	 * @throws VaultException When it cannot be decrypted or no current key is ready.
	 */
	public function reseal( string $sealed, string $context ): string {
		return $this->encrypt( $this->decrypt( $sealed, $context ), $context );
	}

	/**
	 * The keyed hash of a data subject's identity under the current key (ADR-0028):
	 * HMAC-SHA-256 with the key's derived subject key, 64 hex characters. Equal identities
	 * give equal hashes under one key; nothing can be learned from it without the master key.
	 *
	 * @param string $identity Normalized identity, from DataSubject.
	 * @throws VaultException When no current key is ready.
	 */
	public function subject_ref( string $identity ): string {
		$id  = $this->keyring->current_id();
		$key = null === $id ? null : $this->keyring->subject_key( $id );
		if ( null === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::UNAVAILABLE );
		}

		return hash_hmac( 'sha256', $identity, $key );
	}

	/**
	 * The keyed hashes of an identity under every configured key, current first: during a
	 * rotation, a record not yet re-hashed carries the previous key's hash.
	 *
	 * @param string $identity Normalized identity.
	 * @return list<string>
	 */
	public function subject_refs( string $identity ): array {
		$refs = array();
		foreach ( array( $this->keyring->current_id(), $this->keyring->previous_id() ) as $id ) {
			$key = null === $id ? null : $this->keyring->subject_key( $id );
			if ( null !== $key ) {
				$refs[] = hash_hmac( 'sha256', $identity, $key );
			}
		}

		return array_values( array_unique( $refs ) );
	}

	/**
	 * The prefix every value encrypted with a key starts with.
	 *
	 * @param string $id Key ID.
	 */
	public static function key_prefix( string $id ): string {
		return self::PREFIX . '.' . $id . '.';
	}

	/**
	 * Splits a sealed value into its key ID and binary payload.
	 *
	 * @param string $sealed Encrypted value.
	 * @return array{0: string, 1: string}
	 * @throws VaultException When it is malformed.
	 */
	private static function parse( string $sealed ): array {
		$parts = explode( '.', $sealed );
		if ( 3 !== count( $parts ) || self::PREFIX !== $parts[0] || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $parts[1] ) || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $parts[2] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::MALFORMED );
		}

		try {
			$payload = sodium_base642bin( $parts[2], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		} catch ( SodiumException ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::MALFORMED );
		}

		if ( strlen( $payload ) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code only; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new VaultException( VaultException::MALFORMED );
		}

		return array( $parts[1], $payload );
	}

	/**
	 * Associated data binding a ciphertext to its format, key and record.
	 *
	 * @param string $id      Key ID.
	 * @param string $context Record context.
	 */
	private static function associated_data( string $id, string $context ): string {
		return self::PREFIX . "\0" . $id . "\0" . $context;
	}
}
