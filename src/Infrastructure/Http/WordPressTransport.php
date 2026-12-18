<?php
/**
 * WordPress transport.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Http;

use WPVibes\WebhookCraft\Application\Execution\OutboundRequest;
use WPVibes\WebhookCraft\Application\Execution\TransportInterface;
use WPVibes\WebhookCraft\Application\Execution\TransportResult;
use WPVibes\WebhookCraft\Engine\Request\UrlPolicy;

/**
 * Sends one request through WordPress's safe HTTP API (ARCHITECTURE.md §10; ADR-0018;
 * decisions D26 and D28).
 *
 * 1. The URL passes the static endpoint policy again, ports included.
 * 2. A host name is resolved (A and AAAA). Every address must be public, otherwise the
 *    request is `blocked`; a name that does not resolve is proven not sent.
 * 3. The request goes through `wp_safe_remote_request()` with no redirects, TLS
 *    verification, the request's timeout and a 64 KiB response limit. These are enforced
 *    again on WordPress's own filters, last, for this request only, so another plugin
 *    cannot relax them.
 * 4. cURL connects only to the address checked in step 2 (`CURLOPT_RESOLVE`), so a name
 *    that changes between the check and the connection cannot redirect it (DNS rebinding).
 *    The send gate holds deliveries when WordPress would not use cURL or a proxy is
 *    configured (D26), so the pin always applies.
 * 5. The status and `Retry-After` are kept; the body is never read.
 *
 * A cURL failure before any request byte left (name resolution, connection, TLS handshake)
 * is proven not sent; a timeout or any other failure is unknown.
 */
final class WordPressTransport implements TransportInterface {

	/**
	 * Most response bytes read (§10).
	 */
	public const RESPONSE_LIMIT_BYTES = 65536;

	/**
	 * Error code when cURL would not take the address pin; the request was not sent.
	 */
	public const PIN_FAILED = 'webhook_craft_pin_failed';

	/**
	 * Codes of the cURL errors that happen before the request is written.
	 */
	private const NOT_SENT = array(
		6  => 'webhook_craft_dns_failed',
		7  => 'webhook_craft_connect_failed',
		35 => 'webhook_craft_tls_failed',
		51 => 'webhook_craft_tls_failed',
		53 => 'webhook_craft_tls_failed',
		54 => 'webhook_craft_tls_failed',
		58 => 'webhook_craft_tls_failed',
		59 => 'webhook_craft_tls_failed',
		60 => 'webhook_craft_tls_failed',
		66 => 'webhook_craft_tls_failed',
		77 => 'webhook_craft_tls_failed',
		83 => 'webhook_craft_tls_failed',
		90 => 'webhook_craft_tls_failed',
		91 => 'webhook_craft_tls_failed',
	);

	/**
	 * Constructor.
	 *
	 * @param ResolverInterface $resolver   Name resolution.
	 * @param string            $user_agent User agent, without the site's address.
	 */
	public function __construct(
		private readonly ResolverInterface $resolver,
		private readonly string $user_agent
	) {
	}

	/**
	 * Sends the request.
	 *
	 * @param OutboundRequest $request Request.
	 */
	public function send( OutboundRequest $request ): TransportResult {
		$started = hrtime( true );

		$violation = UrlPolicy::violation( $request->url );
		$target    = null === $violation ? self::target( $request->url ) : null;
		if ( null === $target ) {
			return TransportResult::blocked( $violation ?? 'webhook_craft_invalid_url', self::since( $started ) );
		}

		list( $host, $port, $literal ) = $target;

		$addresses = $literal ? array( $host ) : $this->resolver->resolve( $host );
		if ( null === $addresses || array() === $addresses ) {
			return TransportResult::not_sent( 'webhook_craft_dns_failed', self::since( $started ) );
		}

		foreach ( $addresses as $address ) {
			if ( ! UrlPolicy::public_ip( $address ) ) {
				return TransportResult::blocked( 'webhook_craft_destination_not_public', self::since( $started ) );
			}
		}

		$url  = $request->url;
		$args = $this->arguments( $request );

		$enforce = static function ( $parsed, $requested ) use ( $url, $args ) {
			if ( $requested !== $url || ! is_array( $parsed ) ) {
				return $parsed;
			}

			// The plugin's request, exactly: no header, body or option added or relaxed.
			return array_merge( $parsed, $args );
		};
		$verify  = static fn ( $verify, $requested = null ) => $requested === $url ? true : $verify;
		$pin     = $literal ? null : self::pin( $host, $port, $addresses );
		$pinning = static function ( $handle, $parsed, $requested ) use ( $url, $pin ): void {
			if ( null === $pin || $requested !== $url ) {
				return;
			}

			// This fires before cURL writes anything. Unless cURL takes the pin, the request is
			// abandoned: WordPress turns this exception into an error and nothing is sent (D26).
			// It is the plugin's one cURL call: an option on the handle WordPress created, set
			// through core's documented hook; the request itself goes through the HTTP API
			// (ADR-0018, D29).
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Address pinning on WordPress's own handle; no HTTP API option pins an address.
			if ( ! $handle instanceof \CurlHandle || true !== curl_setopt( $handle, CURLOPT_RESOLVE, array( $pin ) ) ) {
				throw new \WpOrg\Requests\Exception( esc_html( self::PIN_FAILED ), 'webhook_craft' );
			}
		};

		add_filter( 'http_request_args', $enforce, PHP_INT_MAX, 2 );
		add_filter( 'https_ssl_verify', $verify, PHP_INT_MAX, 2 );
		if ( null !== $pin ) {
			add_action( 'http_api_curl', $pinning, PHP_INT_MAX, 3 );
		}
		try {
			$response = wp_safe_remote_request( $url, $args );
		} finally {
			remove_filter( 'http_request_args', $enforce, PHP_INT_MAX );
			remove_filter( 'https_ssl_verify', $verify, PHP_INT_MAX );
			remove_action( 'http_api_curl', $pinning, PHP_INT_MAX );
		}

		$elapsed = self::since( $started );
		if ( is_wp_error( $response ) ) {
			return self::failure( $response->get_error_message(), $elapsed );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			return TransportResult::unknown( 'webhook_craft_response_malformed', $elapsed );
		}

		$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );

		return TransportResult::response( $status, is_string( $retry_after ) && '' !== $retry_after ? $retry_after : null, $elapsed );
	}

	/**
	 * The arguments for `wp_safe_remote_request()`.
	 *
	 * @param OutboundRequest $request Request.
	 * @return array<string, mixed>
	 */
	private function arguments( OutboundRequest $request ): array {
		$headers = array();
		foreach ( $request->headers as list( $name, $value ) ) {
			$headers[ $name ] = $value;
		}

		$args = array(
			'method'              => $request->method,
			'headers'             => $headers,
			'timeout'             => $request->timeout_seconds,
			'redirection'         => 0,
			'sslverify'           => true,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => self::RESPONSE_LIMIT_BYTES,
			'blocking'            => true,
			'stream'              => false,
			'cookies'             => array(),
			'user-agent'          => $this->user_agent,
			'body'                => $request->body,
		);

		return $args;
	}

	/**
	 * The host, port and whether the host is an IP literal, of a URL that passed the policy.
	 *
	 * @param string $url URL.
	 * @return array{string, int, bool}|null
	 */
	private static function target( string $url ): ?array {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}

		$host    = strtolower( trim( $host, '[]' ) );
		$literal = false !== filter_var( $host, FILTER_VALIDATE_IP );

		return array( $host, is_int( $port ) ? $port : 443, $literal );
	}

	/**
	 * The `CURLOPT_RESOLVE` entry pinning a host to the first checked address, IPv4 first.
	 *
	 * @param string $host      Host name.
	 * @param int    $port      Port.
	 * @param array  $addresses Checked addresses.
	 * @phpstan-param list<string> $addresses
	 */
	public static function pin( string $host, int $port, array $addresses ): string {
		$ipv4 = array_values( array_filter( $addresses, static fn ( string $address ): bool => false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) );
		$pick = $ipv4[0] ?? $addresses[0];

		return $host . ':' . $port . ':' . ( str_contains( $pick, ':' ) ? '[' . $pick . ']' : $pick );
	}

	/**
	 * The result of a failed request: proven not sent for a cURL failure before the request
	 * was written, unknown otherwise.
	 *
	 * @param string $message    WordPress error message.
	 * @param int    $elapsed_ms Time spent.
	 */
	private static function failure( string $message, int $elapsed_ms ): TransportResult {
		if ( self::PIN_FAILED === $message ) {
			return TransportResult::not_sent( self::PIN_FAILED, $elapsed_ms );
		}

		if ( 1 === preg_match( '/^cURL error ([0-9]{1,3}):/', $message, $match ) ) {
			$errno = (int) $match[1];
			if ( isset( self::NOT_SENT[ $errno ] ) ) {
				return TransportResult::not_sent( self::NOT_SENT[ $errno ], $elapsed_ms );
			}

			return TransportResult::unknown( 28 === $errno ? 'webhook_craft_timeout' : 'webhook_craft_transport_error', $elapsed_ms );
		}

		return TransportResult::unknown( 'webhook_craft_transport_error', $elapsed_ms );
	}

	/**
	 * Milliseconds since a `hrtime()` reading.
	 *
	 * @param int|float $started Start.
	 */
	private static function since( int|float $started ): int {
		return (int) ( ( hrtime( true ) - $started ) / 1000000 );
	}
}
