<?php
/**
 * Frozen request encoding.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Request\HeaderPolicy;
use WPVibes\WebhookCraft\Engine\Request\RequestPlan;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;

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
	 * Members every version 1 request has. `idempotency_header` is the only optional one.
	 */
	private const MEMBERS = array( 'v', 'method', 'url', 'headers', 'content_type', 'body_base64', 'timeout_seconds', 'authentication', 'credential_id' );

	/**
	 * Decodes a stored request and checks it against the request policy again, so a request
	 * that could never have been planned is not sent (ADR-0017 §4).
	 *
	 * - The request is a JSON object, and every member is present, nullable ones included,
	 *   with no others; only `idempotency_header` may be missing, in requests frozen in
	 *   checkpoint 2B.
	 * - The method, authentication type and timeout are ones a flow may use; a credential is
	 *   referenced exactly when authentication is not `none`.
	 * - Headers are a list of name and value pairs that pass the header policy, with the
	 *   idempotency header reserved and no `Content-Type` among them; the idempotency header
	 *   name passes the name policy.
	 * - A body and its content type are both present or both absent, never for GET, and the
	 *   body is within the size limit.
	 *
	 * The URL is checked by the worker, which blocks a delivery whose destination no longer
	 * passes the endpoint policy.
	 *
	 * @param string $json Decrypted request.
	 * @throws \RuntimeException When it is not a well-formed version 1 request.
	 */
	public static function decode( string $json ): StoredRequest {
		// Objects stay objects, so a JSON object is never mistaken for a list: only the root is
		// an object, and headers and each header pair must be JSON arrays.
		$root = json_decode( $json, false, 8 );
		if ( ! $root instanceof \stdClass ) {
			self::reject();
		}
		$data = get_object_vars( $root );

		$keys = array_keys( $data );
		if ( array() !== array_diff( self::MEMBERS, $keys ) || array() !== array_diff( $keys, self::MEMBERS, array( 'idempotency_header' ) ) || self::VERSION !== $data['v'] ) {
			self::reject();
		}

		$method         = $data['method'];
		$url            = $data['url'];
		$timeout        = $data['timeout_seconds'];
		$authentication = $data['authentication'];
		$credential     = $data['credential_id'];
		$content_type   = $data['content_type'];
		$encoded_body   = $data['body_base64'];
		$idempotency    = $data['idempotency_header'] ?? null;

		if (
			! is_string( $method ) || ! in_array( $method, FlowSchema::METHODS, true )
			|| ! is_string( $url ) || '' === $url || strlen( $url ) > RequestPlanner::MAX_URL_BYTES
			|| ! is_int( $timeout ) || $timeout < FlowSchema::MIN_TIMEOUT_SECONDS || $timeout > FlowSchema::MAX_TIMEOUT_SECONDS
			|| ! is_string( $authentication ) || ! in_array( $authentication, FlowSchema::AUTHENTICATION_TYPES, true )
			|| ( 'none' === $authentication ? null !== $credential : ! is_int( $credential ) || $credential < 1 )
			|| ( null !== $idempotency && ( ! is_string( $idempotency ) || null !== HeaderPolicy::name_violation( $idempotency ) ) )
			|| ( null !== $content_type && ( ! is_string( $content_type ) || null !== HeaderPolicy::violation( array( array( 'Content-Type', $content_type ) ), 'text' ) ) )
			|| ( null !== $encoded_body && ! is_string( $encoded_body ) )
			|| ( null === $content_type ) !== ( null === $encoded_body )
			|| ( 'GET' === $method && null !== $encoded_body )
		) {
			self::reject();
		}

		$body = null;
		if ( is_string( $encoded_body ) ) {
			try {
				$body = sodium_base642bin( $encoded_body, SODIUM_BASE64_VARIANT_ORIGINAL );
			} catch ( \SodiumException ) {
				self::reject();
			}

			if ( strlen( $body ) > FlowSchema::MAX_BODY_BYTES ) {
				self::reject();
			}
		}

		return new StoredRequest( $method, $url, self::headers( $data['headers'], $idempotency ), $content_type, $body, $timeout, $authentication, $credential, $idempotency );
	}

	/**
	 * The static headers: a list of at most the header limit of exact name and value pairs
	 * that pass the header policy.
	 *
	 * @param mixed       $headers     Stored headers.
	 * @param string|null $idempotency Receiver-idempotency header, reserved.
	 * @return list<array{string,string}>
	 * @throws \RuntimeException When they do not.
	 */
	private static function headers( mixed $headers, ?string $idempotency ): array {
		if ( ! is_array( $headers ) || ! array_is_list( $headers ) || count( $headers ) > FlowSchema::MAX_HEADERS ) {
			self::reject();
		}

		$pairs = array();
		foreach ( $headers as $header ) {
			if ( ! is_array( $header ) || ! array_is_list( $header ) || 2 !== count( $header ) || ! is_string( $header[0] ) || ! is_string( $header[1] ) ) {
				self::reject();
			}
			$pairs[] = array( $header[0], $header[1] );
		}

		// A JSON body format allows no Content-Type among the static headers: the planner
		// moved it to the request's content type.
		if ( null !== HeaderPolicy::violation( $pairs, 'json', null === $idempotency ? array() : array( $idempotency ) ) ) {
			self::reject();
		}

		return $pairs;
	}

	/**
	 * Rejects a stored request.
	 *
	 * @throws \RuntimeException Always.
	 */
	private static function reject(): never {
		throw new \RuntimeException( 'webhook_craft_request_unreadable' );
	}
}
