<?php
/**
 * Destination URL policy.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

/**
 * Static checks on a destination URL and the structured query appended to it
 * (ARCHITECTURE.md §10). Used when a flow is published and again when a request is planned.
 *
 * - HTTPS only, printable ASCII only (international names and paths must be encoded),
 *   at most 2048 bytes.
 * - A host is required; userinfo and fragments are rejected. An explicit port must be 443 or
 *   8080, the HTTPS ports WordPress's safe HTTP API accepts (decision D28).
 * - The host must be a DNS name or an IP literal. Names that only resolve locally
 *   (`localhost`, `*.localhost`, `*.local`, `*.internal`, `*.home.arpa`) and IP literals in
 *   loopback, private, link-local, reserved or multicast ranges are rejected. DNS answers
 *   are checked by the transport before sending (checkpoint 2D, ADR-0018), not here.
 * - The URL's own query may not repeat a key, and appended keys may neither repeat nor
 *   collide with it, so no key is ambiguous.
 *
 * Nothing here returns or logs the URL itself.
 */
final class UrlPolicy {

	public const MAX_BYTES = 2048;

	/**
	 * Explicit ports a destination may use (D28). Without a port, HTTPS uses 443.
	 */
	public const ALLOWED_PORTS = array( 443, 8080 );

	/**
	 * Hosts that only make sense inside a network.
	 */
	private const LOCAL_SUFFIXES = array( '.localhost', '.local', '.internal', '.home.arpa' );

	/**
	 * Why a URL is not acceptable, or null when it is.
	 *
	 * @param string $url URL.
	 */
	public static function violation( string $url ): ?string {
		if ( strlen( $url ) > self::MAX_BYTES || 1 !== preg_match( '/^[\x21-\x7E]+\z/', $url ) ) {
			return 'webhook_craft_invalid_url';
		}

		if ( 0 !== strncasecmp( $url, 'https://', 8 ) ) {
			return 'webhook_craft_url_not_https';
		}

		if ( str_contains( $url, '#' ) ) {
			return 'webhook_craft_url_fragment';
		}

		// Authority up to the first `/` or `?`; the rest is path and query.
		if ( 1 !== preg_match( '/^https:\/\/([^\/?]*)(\/[^?]*)?(?:\?(.*))?\z/is', $url, $parts ) ) {
			return 'webhook_craft_invalid_url';
		}

		$authority = $parts[1];
		if ( str_contains( $authority, '@' ) ) {
			return 'webhook_craft_url_userinfo';
		}

		if ( 1 !== preg_match( '/^(\[[^\]]*\]|[^:\[\]]+)(?::([0-9]{1,5}))?\z/', $authority, $host_port ) ) {
			return 'webhook_craft_invalid_url';
		}

		if ( isset( $host_port[2] ) && ( (int) $host_port[2] < 1 || (int) $host_port[2] > 65535 ) ) {
			return 'webhook_craft_invalid_url';
		}

		if ( isset( $host_port[2] ) && ! in_array( (int) $host_port[2], self::ALLOWED_PORTS, true ) ) {
			return 'webhook_craft_url_port_not_allowed';
		}

		$host_violation = self::host_violation( strtolower( $host_port[1] ) );
		if ( null !== $host_violation ) {
			return $host_violation;
		}

		return null === self::query_keys( $parts[3] ?? '' ) ? 'webhook_craft_query_key_ambiguous' : null;
	}

	/**
	 * The index of the first structured query key that repeats, or that is already a key of
	 * the URL's own query (compared decoded), or null. Keys are static, so publishing checks
	 * this before any value is compiled.
	 *
	 * @param string $url  URL that passed {@see self::violation()}.
	 * @param array  $keys Structured keys, in order.
	 * @phpstan-param list<string> $keys
	 */
	public static function colliding_key( string $url, array $keys ): ?int {
		$query = strpos( $url, '?' );
		$seen  = array_fill_keys( self::query_keys( false === $query ? '' : substr( $url, $query + 1 ) ) ?? array(), true );

		foreach ( $keys as $index => $key ) {
			if ( isset( $seen[ $key ] ) ) {
				return $index;
			}
			$seen[ $key ] = true;
		}

		return null;
	}

	/**
	 * Appends structured query parameters, encoded once with RFC 3986 rules.
	 *
	 * @param string                     $url        URL that passed {@see self::violation()}.
	 * @param list<array{string,string}> $parameters Key and value pairs.
	 * @throws RequestPlanException When a key repeats or collides with the URL's own query.
	 */
	public static function with_query( string $url, array $parameters ): string {
		if ( array() === $parameters ) {
			return $url;
		}

		$query    = strpos( $url, '?' );
		$existing = self::query_keys( false === $query ? '' : substr( $url, $query + 1 ) ) ?? array();
		$seen     = array_fill_keys( $existing, true );
		$encoded  = array();

		foreach ( $parameters as $index => $parameter ) {
			if ( isset( $seen[ $parameter[0] ] ) ) {
				RequestPlanException::raise( 'webhook_craft_query_key_ambiguous', '/destination/query/' . $index . '/key' );
			}
			$seen[ $parameter[0] ] = true;
			$encoded[]             = rawurlencode( $parameter[0] ) . '=' . rawurlencode( $parameter[1] );
		}

		if ( false === $query ) {
			$separator = '?';
		} else {
			$separator = str_ends_with( $url, '?' ) || str_ends_with( $url, '&' ) ? '' : '&';
		}

		return $url . $separator . implode( '&', $encoded );
	}

	/**
	 * Why a host is not acceptable, or null.
	 *
	 * @param string $host Lowercase host; IPv6 literals in brackets.
	 */
	private static function host_violation( string $host ): ?string {
		if ( str_starts_with( $host, '[' ) ) {
			$address = substr( $host, 1, -1 );
			if ( ! str_ends_with( $host, ']' ) || false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return 'webhook_craft_invalid_url';
			}

			return self::public_ip( $address ) ? null : 'webhook_craft_url_host_not_public';
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return self::public_ip( $host ) ? null : 'webhook_craft_url_host_not_public';
		}

		// A name: dot-separated labels of letters, digits and inner hyphens; a trailing dot is
		// not accepted, and a final label of digits only would be an ambiguous IPv4 form.
		if ( strlen( $host ) > 253 || 1 !== preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host ) || 1 === preg_match( '/(?:^|\.)[0-9]+\z/', $host ) ) {
			return 'webhook_craft_invalid_url';
		}

		if ( 'localhost' === $host ) {
			return 'webhook_craft_url_host_not_public';
		}

		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return 'webhook_craft_url_host_not_public';
			}
		}

		return null;
	}

	/**
	 * Whether an IP address is publicly routable: the rule for IP literals here, and for every
	 * address a destination name resolves to before sending.
	 *
	 * @param string $address IPv4 or IPv6 address, without brackets.
	 */
	public static function public_ip( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$packed = inet_pton( $address );
		if ( false === $packed ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			$first = ord( $packed[0] );

			// Multicast, and 100.64.0.0/10 (shared address space), which PHP does not flag.
			return $first < 224 && ! ( 100 === $first && 64 === ( ord( $packed[1] ) & 0xC0 ) );
		}

		// Checked here too, whatever the PHP version flags: multicast (ff00::/8), unique local
		// (fc00::/7), link-local (fe80::/10), and loopback, unspecified, IPv4-mapped and
		// -compatible forms (the first 80 bits zero).
		$first  = ord( $packed[0] );
		$second = ord( $packed[1] );

		return 0xFF !== $first
			&& 0xFC !== ( $first & 0xFE )
			&& ! ( 0xFE === $first && 0x80 === ( $second & 0xC0 ) )
			&& ! str_starts_with( $packed, str_repeat( "\0", 10 ) );
	}

	/**
	 * Decoded keys of a query string, or null when one repeats.
	 *
	 * @param string $query Query, without `?`.
	 * @return list<string>|null
	 */
	private static function query_keys( string $query ): ?array {
		$keys = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}

			$equals = strpos( $pair, '=' );
			$key    = urldecode( false === $equals ? $pair : substr( $pair, 0, $equals ) );
			if ( isset( $keys[ $key ] ) ) {
				return null;
			}
			$keys[ $key ] = true;
		}

		return array_map( 'strval', array_keys( $keys ) );
	}
}
