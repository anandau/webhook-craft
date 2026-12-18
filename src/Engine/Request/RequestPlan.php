<?php
/**
 * Planned request.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

/**
 * A request ready to freeze: the method, the full URL with its query, the static headers,
 * the exact body bytes and their content type. Authentication is a reference only (the
 * credential alias); the secret is attached when sending.
 *
 * The URL and headers may hold secrets: the plan is persisted only encrypted, and never
 * logged.
 */
final class RequestPlan {

	/**
	 * Constructor.
	 *
	 * @param string                     $method          HTTP method.
	 * @param string                     $url             Full URL, query included.
	 * @param list<array{string,string}> $headers         Static headers, in order.
	 * @param string|null                $content_type    Content type, null without a body.
	 * @param string|null                $body            Exact body bytes, null for no body.
	 * @param string                     $authentication  `none`, `bearer`, `basic` or `api_key_header`.
	 * @param string|null                $credential      Credential alias, null for `none`.
	 * @param int                        $timeout_seconds Timeout.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $url,
		public readonly array $headers,
		public readonly ?string $content_type,
		public readonly ?string $body,
		public readonly string $authentication,
		public readonly ?string $credential,
		public readonly int $timeout_seconds
	) {
	}
}
