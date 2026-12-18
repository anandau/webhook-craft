<?php
/**
 * Master key readiness check.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Security;

/**
 * Reports whether an external master key is provisioned (ADR-0002), without exposing it.
 *
 * Phase 0 only checks readiness for the health screen; no encryption happens yet. The key
 * must be 32 random bytes, base64 encoded, provided via the WEBHOOK_CRAFT_MASTER_KEY
 * constant or environment variable. There is deliberately no database or salt fallback.
 */
final class MasterKeyReadiness {

	public const READY     = 'ready';
	public const MISSING   = 'missing';
	public const MALFORMED = 'malformed';

	public const KEY_BYTES = 32;

	/**
	 * Classifies a raw configured value.
	 *
	 * @param string|null $configured Raw configured value, or null when not configured.
	 * @return string One of the READY, MISSING or MALFORMED constants.
	 */
	public static function evaluate( ?string $configured ): string {
		if ( null === $configured || '' === trim( $configured ) ) {
			return self::MISSING;
		}

		$decoded = self::decode( $configured );
		if ( null === $decoded ) {
			return self::MALFORMED;
		}

		self::wipe( $decoded );

		return self::READY;
	}

	/**
	 * Decodes a configured key: its 32 bytes, or null when it is not strict base64 of exactly
	 * 32 bytes. The caller owns the returned key material and wipes it after use.
	 *
	 * @param string $configured Raw configured value.
	 */
	public static function decode( string $configured ): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding operator-provisioned key material, not obfuscated code.
		$decoded = base64_decode( trim( $configured ), true );

		if ( false === $decoded ) {
			return null;
		}

		if ( self::KEY_BYTES !== strlen( $decoded ) ) {
			self::wipe( $decoded );

			return null;
		}

		return $decoded;
	}

	/**
	 * Wipes key material. Only the native sodium extension can wipe memory: the sodium_compat
	 * copy that WordPress bundles throws from `sodium_memzero`, so without the extension the
	 * reference is cleared instead.
	 *
	 * @param string $secret Secret, by reference; empty afterwards.
	 */
	public static function wipe( string &$secret ): void {
		if ( extension_loaded( 'sodium' ) ) {
			// sodium_memzero() wipes the buffer the reference points to and leaves null.
			$buffer = &$secret;
			sodium_memzero( $buffer );
		}

		$secret = '';
	}

	/**
	 * Reads the configured value from the constant, falling back to the environment.
	 *
	 * @return string|null
	 */
	public static function configured_value(): ?string {
		if ( defined( 'WEBHOOK_CRAFT_MASTER_KEY' ) ) {
			$value = constant( 'WEBHOOK_CRAFT_MASTER_KEY' );

			return is_string( $value ) ? $value : '';
		}

		$value = getenv( 'WEBHOOK_CRAFT_MASTER_KEY' );

		return false === $value ? null : $value;
	}
}
