<?php
/**
 * Transport result.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * What a transport learned about one request (ARCHITECTURE.md §10).
 *
 * - `response`: a complete HTTP response arrived, with its status.
 * - `not_sent`: the transport can prove no request byte left the site (for example the name
 *   did not resolve, or the connection was refused). Only this is safe to retry blindly.
 * - `blocked`: the destination failed a send-time check (a name resolving to a non-public
 *   address); nothing was sent, and the delivery must not be retried blindly.
 * - `unknown`: anything else, such as a timeout, a reset, a malformed response or an error
 *   that cannot say how far the request got. The receiver may have acted on it.
 */
final class TransportResult {

	public const RESPONSE = 'response';
	public const NOT_SENT = 'not_sent';
	public const UNKNOWN  = 'unknown';
	public const BLOCKED  = 'blocked';

	/**
	 * Constructor.
	 *
	 * @param string      $kind        One of the kinds above.
	 * @param int|null    $status      HTTP status, for a response.
	 * @param string|null $retry_after The `Retry-After` header, for a response.
	 * @param int         $duration_ms Time spent.
	 * @param string|null $error_code  Stable error code, when there is no response.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly ?int $status,
		public readonly ?string $retry_after,
		public readonly int $duration_ms,
		public readonly ?string $error_code
	) {
	}

	/**
	 * A complete response.
	 *
	 * @param int         $status      HTTP status, 100–599.
	 * @param string|null $retry_after `Retry-After` header.
	 * @param int         $duration_ms Time spent.
	 * @throws \InvalidArgumentException When the status is out of range.
	 */
	public static function response( int $status, ?string $retry_after, int $duration_ms ): self {
		if ( $status < 100 || $status > 599 ) {
			throw new \InvalidArgumentException( 'webhook_craft_invalid_http_status' );
		}

		return new self( self::RESPONSE, $status, $retry_after, max( 0, $duration_ms ), null );
	}

	/**
	 * Proven not sent.
	 *
	 * @param string $error_code  Stable error code.
	 * @param int    $duration_ms Time spent.
	 */
	public static function not_sent( string $error_code, int $duration_ms ): self {
		return new self( self::NOT_SENT, null, null, max( 0, $duration_ms ), $error_code );
	}

	/**
	 * Refused by a send-time destination check; nothing was sent.
	 *
	 * @param string $error_code  Stable error code.
	 * @param int    $duration_ms Time spent.
	 */
	public static function blocked( string $error_code, int $duration_ms ): self {
		return new self( self::BLOCKED, null, null, max( 0, $duration_ms ), $error_code );
	}

	/**
	 * Outcome unknown.
	 *
	 * @param string $error_code  Stable error code.
	 * @param int    $duration_ms Time spent.
	 */
	public static function unknown( string $error_code, int $duration_ms ): self {
		return new self( self::UNKNOWN, null, null, max( 0, $duration_ms ), $error_code );
	}
}
