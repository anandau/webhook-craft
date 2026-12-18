<?php
/**
 * Stored request.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

/**
 * A decoded frozen request (ADR-0016 §4): exactly what every attempt of a delivery sends,
 * before the plugin's own headers and the credential's authentication are added.
 */
final class StoredRequest {

	/**
	 * Constructor.
	 *
	 * @param string                     $method             Method.
	 * @param string                     $url                URL with its query.
	 * @param list<array{string,string}> $headers            Static headers, in order.
	 * @param string|null                $content_type       Content type, null without a body.
	 * @param string|null                $body               Exact body bytes, null for none.
	 * @param int                        $timeout_seconds    Timeout.
	 * @param string                     $authentication     Authentication type.
	 * @param int|null                   $credential_id      Credential ID.
	 * @param string|null                $idempotency_header Receiver-idempotency header name.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $url,
		public readonly array $headers,
		public readonly ?string $content_type,
		public readonly ?string $body,
		public readonly int $timeout_seconds,
		public readonly string $authentication,
		public readonly ?int $credential_id,
		public readonly ?string $idempotency_header
	) {
	}
}
