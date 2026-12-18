<?php
/**
 * Recorded site origin.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\System;

/**
 * The site's identity for the send gate (ARCHITECTURE.md §12 staging and cloning, §15;
 * decisions D23 and D27): the home URL's host, port and path, lowercased, without the scheme
 * or a trailing slash, such as `shop.example.com/store`.
 *
 * It is recorded once, on activation or on the first boot without one, in option
 * `webhook_craft_origin`. A clone or a URL change then no longer matches, and deliveries are
 * held. An administrator who moved the site on purpose records the new origin in the
 * settings (`SendControl`), after choosing what happens to waiting deliveries.
 */
final class SiteOrigin {

	public const OPTION = 'webhook_craft_origin';

	/**
	 * The current site's origin, or an empty string when its home URL has no host.
	 */
	public static function current(): string {
		return self::of( home_url() );
	}

	/**
	 * The origin of a URL, or an empty string when it has no host.
	 *
	 * @param string $url URL.
	 */
	public static function of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}

		$port = wp_parse_url( $url, PHP_URL_PORT );
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return strtolower( $host . ( is_int( $port ) ? ':' . $port : '' ) . rtrim( is_string( $path ) ? $path : '', '/' ) );
	}

	/**
	 * The recorded origin, or null when none is recorded.
	 */
	public static function recorded(): ?string {
		$recorded = get_option( self::OPTION );

		return is_string( $recorded ) && '' !== $recorded ? $recorded : null;
	}

	/**
	 * Replaces the recorded origin with the current one, after an administrator's review.
	 *
	 * @return bool Whether the current origin is now recorded.
	 */
	public static function rerecord(): bool {
		$current = self::current();
		if ( '' === $current ) {
			return false;
		}

		if ( self::recorded() !== $current ) {
			update_option( self::OPTION, $current, true );
		}

		return self::recorded() === $current;
	}

	/**
	 * Records the current origin if none is recorded yet; an existing one is never replaced.
	 */
	public static function record_if_absent(): void {
		$current = self::current();
		if ( null === self::recorded() && '' !== $current ) {
			add_option( self::OPTION, $current, '', true );
		}
	}
}
