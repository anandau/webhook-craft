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

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding operator-provisioned key material, not obfuscated code.
		$decoded = base64_decode( trim( $configured ), true );
		$ready   = false !== $decoded && self::KEY_BYTES === strlen( $decoded );

		if ( false !== $decoded && function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $decoded );
		}

		return $ready ? self::READY : self::MALFORMED;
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
