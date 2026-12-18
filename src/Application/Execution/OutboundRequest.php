<?php
/**
 * Outbound request.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * One attempt's request as handed to the transport: the stored request with the plugin's
 * delivery and event IDs, the idempotency key when the receiver asserted support, and the
 * authentication header. It holds the credential's secret, so it is never stored or logged.
 */
final class OutboundRequest {

	/**
	 * Constructor.
	 *
	 * @param string                     $method          Method.
	 * @param string                     $url             URL.
	 * @param list<array{string,string}> $headers         All headers, in order.
	 * @param string|null                $body            Exact body bytes, null for none.
	 * @param int                        $timeout_seconds Timeout.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $url,
		public readonly array $headers,
		public readonly ?string $body,
		public readonly int $timeout_seconds
	) {
	}
}
