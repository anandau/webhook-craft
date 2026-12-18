<?php
/**
 * Site send gate.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\System;

use WPVibes\WebhookCraft\Application\Execution\SendGateInterface;

/**
 * Whether this site may send webhooks (ARCHITECTURE.md §12, §15; decisions D23, D26, D27;
 * ADR-0018). Sending is off unless every condition holds; the first that fails is the
 * reason shown on the health screen:
 *
 * 0. `webhook_craft_paused`: an administrator paused sending (`GlobalPause`, D36).
 * 1. `webhook_craft_not_production`: `wp_get_environment_type()` is not `production`.
 * 2. `webhook_craft_outbound_disabled`: the constant `WEBHOOK_CRAFT_OUTBOUND_ENABLED` is not
 *    defined as `true`.
 * 3. `webhook_craft_origin_unrecorded` or `webhook_craft_origin_mismatch`: the site does not
 *    match its recorded origin (`SiteOrigin`), as after a clone or a URL change.
 * 4. `webhook_craft_resume_required`: the plugin was reactivated while deliveries were
 *    waiting; they are not resent without an acknowledgement (§15), given in the settings
 *    (`SendControl`).
 * 5. `webhook_craft_curl_unavailable`: WordPress would not send with cURL, so the checked
 *    address could not be pinned (D26).
 * 6. `webhook_craft_proxy_configured`: an HTTP proxy would resolve the name itself (D26).
 *
 * While the gate is closed, deliveries stay queued: they are held, never failed.
 */
final class SiteSendGate implements SendGateInterface {

	public const ENABLED_CONSTANT = 'WEBHOOK_CRAFT_OUTBOUND_ENABLED';

	public const RESUME_OPTION = 'webhook_craft_resume_required';

	/**
	 * Environment variables that make cURL use a proxy for HTTPS.
	 */
	public const PROXY_VARIABLES = array( 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY' );

	/**
	 * Constructor.
	 *
	 * @param string      $environment     `wp_get_environment_type()`.
	 * @param bool        $enabled         Whether the opt-in constant is `true`.
	 * @param string|null $recorded_origin Recorded origin.
	 * @param string      $current_origin  Current origin.
	 * @param bool        $resume_required Whether a resume acknowledgement is pending.
	 * @param bool        $curl            Whether WordPress sends with cURL and can pin.
	 * @param bool        $proxy           Whether an HTTP proxy is configured, in WordPress or
	 *                                     in the environment cURL reads.
	 * @param bool        $paused          Whether an administrator paused sending.
	 */
	public function __construct(
		private readonly string $environment,
		private readonly bool $enabled,
		private readonly ?string $recorded_origin,
		private readonly string $current_origin,
		private readonly bool $resume_required,
		private readonly bool $curl,
		private readonly bool $proxy,
		private readonly bool $paused = false
	) {
	}

	/**
	 * The gate for this site, as it is configured now.
	 */
	public static function from_wordpress(): self {
		return new self(
			wp_get_environment_type(),
			defined( self::ENABLED_CONSTANT ) && true === constant( self::ENABLED_CONSTANT ),
			SiteOrigin::recorded(),
			SiteOrigin::current(),
			false !== get_option( self::RESUME_OPTION ),
			self::curl_ready(),
			self::proxy_configured(),
			GlobalPause::is_paused()
		);
	}

	/**
	 * Whether a request could go through a proxy, which would resolve the name itself and
	 * bypass the pinned address (D26, D30). WordPress's proxy constants count, and so do the
	 * environment variables cURL reads for HTTPS when no proxy is set explicitly, in either
	 * case. A set variable holds deliveries even if `NO_PROXY` might exempt the host: the
	 * check stays conservative.
	 *
	 * @param callable|null $environment Reads an environment variable; `getenv` by default.
	 * @phpstan-param (callable(string): (string|false))|null $environment
	 */
	public static function proxy_configured( ?callable $environment = null ): bool {
		if ( ( new \WP_HTTP_Proxy() )->is_enabled() ) {
			return true;
		}

		$read = $environment ?? static fn ( string $name ): string|false => getenv( $name );
		foreach ( self::PROXY_VARIABLES as $name ) {
			$value = $read( $name );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Why sending is held, or null when it is allowed.
	 */
	public function reason(): ?string {
		if ( $this->paused ) {
			return 'webhook_craft_paused';
		}

		if ( 'production' !== $this->environment ) {
			return 'webhook_craft_not_production';
		}

		if ( ! $this->enabled ) {
			return 'webhook_craft_outbound_disabled';
		}

		if ( null === $this->recorded_origin ) {
			return 'webhook_craft_origin_unrecorded';
		}

		if ( $this->recorded_origin !== $this->current_origin ) {
			return 'webhook_craft_origin_mismatch';
		}

		if ( $this->resume_required ) {
			return 'webhook_craft_resume_required';
		}

		if ( ! $this->curl ) {
			return 'webhook_craft_curl_unavailable';
		}

		return $this->proxy ? 'webhook_craft_proxy_configured' : null;
	}

	/**
	 * Whether sending is allowed.
	 */
	public function allows(): bool {
		return null === $this->reason();
	}

	/**
	 * Whether WordPress's HTTP library will send with cURL over TLS, which it prefers when
	 * available, and cURL can pin an address.
	 */
	private static function curl_ready(): bool {
		return function_exists( 'curl_init' ) && defined( 'CURLOPT_RESOLVE' )
			&& class_exists( \WpOrg\Requests\Transport\Curl::class )
			&& \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => true ) );
	}
}
