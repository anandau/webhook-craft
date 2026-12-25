<?php
/**
 * Whether the AI assistant can be used.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use Throwable;
use WordPress\AiClient\AiClient;
use WPVibes\WebhookCraft\Application\Settings\AiSettings;

/**
 * Exactly one availability state (ADR-0032 §1), checked in this order:
 *
 * 1. `unsupported_wordpress`: no AI Client (WordPress before 7.0).
 * 2. `disabled_by_site`: `wp_supports_ai()` is false (the `WP_AI_SUPPORT` constant or the
 *    `wp_supports_ai` filter).
 * 3. `no_provider`: no AI provider connector is set up in Settings › Connectors.
 * 4. `switched_off`: the plugin's switch is off (the default).
 * 5. `ready`.
 *
 * The check never contacts a provider. Core's own `isConfigured()` can send a request, so a
 * provider counts as set up when its connector is an AI provider the AI Client has
 * registered and its key is stored (option, environment variable or constant), or it needs
 * no key. A key that is set but wrong shows up as a provider error when a proposal is asked.
 */
final class AiAvailability {

	public const UNSUPPORTED_WORDPRESS = 'unsupported_wordpress';
	public const DISABLED_BY_SITE      = 'disabled_by_site';
	public const NO_PROVIDER           = 'no_provider';
	public const SWITCHED_OFF          = 'switched_off';
	public const READY                 = 'ready';

	/**
	 * The current state.
	 */
	public static function state(): string {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! function_exists( 'wp_supports_ai' ) || ! function_exists( 'wp_get_connectors' ) ) {
			return self::UNSUPPORTED_WORDPRESS;
		}

		if ( ! wp_supports_ai() ) {
			return self::DISABLED_BY_SITE;
		}

		if ( array() === self::providers() ) {
			return self::NO_PROVIDER;
		}

		return AiSettings::enabled() ? self::READY : self::SWITCHED_OFF;
	}

	/**
	 * The AI providers set up in Settings › Connectors, by name.
	 *
	 * @return list<array{id: string, name: string}>
	 */
	public static function providers(): array {
		if ( ! function_exists( 'wp_get_connectors' ) || ! class_exists( AiClient::class ) ) {
			return array();
		}

		try {
			$registry   = AiClient::defaultRegistry();
			$connectors = wp_get_connectors();
		} catch ( Throwable $e ) {
			return array();
		}

		$providers = array();
		foreach ( $connectors as $id => $connector ) {
			if ( ! is_string( $id ) || ! is_array( $connector ) || 'ai_provider' !== ( $connector['type'] ?? null ) ) {
				continue;
			}

			try {
				$registered = $registry->hasProvider( $id );
			} catch ( Throwable $e ) {
				$registered = false;
			}

			$auth = is_array( $connector['authentication'] ?? null ) ? $connector['authentication'] : array();
			if ( $registered && self::has_key( $auth ) ) {
				$name        = $connector['name'] ?? null;
				$providers[] = array(
					'id'   => $id,
					'name' => is_string( $name ) && '' !== $name ? $name : $id,
				);
			}
		}

		return $providers;
	}

	/**
	 * The state and providers for the settings screen.
	 *
	 * @return array{enabled: bool, state: string, providers: list<array{id: string, name: string}>}
	 */
	public static function summary(): array {
		return array(
			'enabled'   => AiSettings::enabled(),
			'state'     => self::state(),
			'providers' => self::providers(),
		);
	}

	/**
	 * Whether a connector's key is stored, or it needs none.
	 *
	 * @param array<mixed> $auth Connector authentication data.
	 */
	private static function has_key( array $auth ): bool {
		$method = $auth['method'] ?? null;
		if ( 'none' === $method ) {
			return true;
		}

		if ( 'api_key' !== $method ) {
			return false;
		}

		$env = $auth['env_var_name'] ?? null;
		if ( is_string( $env ) && '' !== $env ) {
			$value = getenv( $env );
			if ( is_string( $value ) && '' !== $value ) {
				return true;
			}
		}

		$constant = $auth['constant_name'] ?? null;
		if ( is_string( $constant ) && '' !== $constant && defined( $constant ) ) {
			$value = constant( $constant );
			if ( is_string( $value ) && '' !== $value ) {
				return true;
			}
		}

		$setting = $auth['setting_name'] ?? null;
		if ( ! is_string( $setting ) || '' === $setting ) {
			return false;
		}

		$stored = get_option( $setting, '' );

		return is_string( $stored ) && '' !== $stored;
	}
}
