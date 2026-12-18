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
 *      "authentication":"bearer","credential_id":12,"idempotency_header":"Idempotency-Key"}
 *
 * The body is base64 so its bytes survive any JSON handling unchanged. Authentication is the
 * credential's ID, never its secret, which is read when sending. `idempotency_header` names
 * the receiver-idempotency header the flow asserted, or is null; requests frozen before it
 * existed (checkpoint 2B) lack it, which reads as null.
 */
final class FrozenRequest {

	public const VERSION = 1;

	/**
	 * Encodes a plan.
	 *
	 * @param RequestPlan $plan          Plan.
	 * @param int|null    $credential_id      Credential, null without authentication.
	 * @param string|null $idempotency_header Receiver-idempotency header name, if asserted.
	 * @throws \RuntimeException When it cannot be encoded.
	 */
	public static function encode( RequestPlan $plan, ?int $credential_id, ?string $idempotency_header = null ): string {
		$json = wp_json_encode(
			array(
				'v'                  => self::VERSION,
				'method'             => $plan->method,
				'url'                => $plan->url,
				'headers'            => $plan->headers,
				'content_type'       => $plan->content_type,
				'body_base64'        => null === $plan->body ? null : sodium_bin2base64( $plan->body, SODIUM_BASE64_VARIANT_ORIGINAL ),
				'timeout_seconds'    => $plan->timeout_seconds,
				'authentication'     => $plan->authentication,
				'credential_id'      => $credential_id,
				'idempotency_header' => $idempotency_header,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		if ( ! is_string( $json ) ) {
			throw new \RuntimeException( 'webhook_craft_request_not_encodable' );
		}

		return $json;
	}

	/**
	 * Decodes a stored request.
	 *
	 * @param string $json Decrypted request.
	 * @throws \RuntimeException When it is not a well-formed version 1 request.
	 */
	public static function decode( string $json ): StoredRequest {
		$data = json_decode( $json, true, 8 );
		if ( ! is_array( $data ) || self::VERSION !== ( $data['v'] ?? null ) ) {
			throw new \RuntimeException( 'webhook_craft_request_unreadable' );
		}

		$headers = array();
		foreach ( is_array( $data['headers'] ?? null ) ? $data['headers'] : array( null ) as $header ) {
			if ( ! is_array( $header ) || ! isset( $header[0], $header[1] ) || ! is_string( $header[0] ) || ! is_string( $header[1] ) ) {
				throw new \RuntimeException( 'webhook_craft_request_unreadable' );
			}
			$headers[] = array( $header[0], $header[1] );
		}

		$body = null;
		if ( is_string( $data['body_base64'] ?? null ) ) {
			try {
				$body = sodium_base642bin( $data['body_base64'], SODIUM_BASE64_VARIANT_ORIGINAL );
			} catch ( \SodiumException ) {
				throw new \RuntimeException( 'webhook_craft_request_unreadable' );
			}
		}

		$credential  = $data['credential_id'] ?? null;
		$idempotency = $data['idempotency_header'] ?? null;
		if (
			! is_string( $data['method'] ?? null ) || ! is_string( $data['url'] ?? null ) || ! is_int( $data['timeout_seconds'] ?? null )
			|| ! is_string( $data['authentication'] ?? null ) || ( null !== $credential && ! is_int( $credential ) )
			|| ( null !== $idempotency && ! is_string( $idempotency ) ) || ( null !== ( $data['content_type'] ?? null ) && ! is_string( $data['content_type'] ) )
			|| ( null !== ( $data['body_base64'] ?? null ) && null === $body )
		) {
			throw new \RuntimeException( 'webhook_craft_request_unreadable' );
		}

		return new StoredRequest( $data['method'], $data['url'], $headers, $data['content_type'] ?? null, $body, $data['timeout_seconds'], $data['authentication'], $credential, $idempotency );
	}
}
