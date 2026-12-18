<?php
/**
 * Frozen request encoding.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use WPVibes\WebhookCraft\Engine\Request\RequestPlan;

/**
 * The stored form of a planned request (ADR-0016): a JSON document, encrypted by the
 * delivery repository, that every attempt sends byte for byte.
 *
 *     {"v":1,"method":"POST","url":"https://…","headers":[["X-A","1"]],
 *      "content_type":"application/json","body_base64":"…","timeout_seconds":15,
 *      "authentication":"bearer","credential_id":12}
 *
 * The body is base64 so its bytes survive any JSON handling unchanged. Authentication is the
 * credential's ID, never its secret, which is read when sending.
 */
final class FrozenRequest {

	public const VERSION = 1;

	/**
	 * Encodes a plan.
	 *
	 * @param RequestPlan $plan          Plan.
	 * @param int|null    $credential_id Credential, null without authentication.
	 * @throws \RuntimeException When it cannot be encoded.
	 */
	public static function encode( RequestPlan $plan, ?int $credential_id ): string {
		$json = wp_json_encode(
			array(
				'v'               => self::VERSION,
				'method'          => $plan->method,
				'url'             => $plan->url,
				'headers'         => $plan->headers,
				'content_type'    => $plan->content_type,
				'body_base64'     => null === $plan->body ? null : sodium_bin2base64( $plan->body, SODIUM_BASE64_VARIANT_ORIGINAL ),
				'timeout_seconds' => $plan->timeout_seconds,
				'authentication'  => $plan->authentication,
				'credential_id'   => $credential_id,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'webhook_craft_request_not_encodable' );
		}

		return $json;
	}
}
