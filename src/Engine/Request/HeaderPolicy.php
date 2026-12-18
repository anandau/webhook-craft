<?php
/**
 * Static header policy.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

/**
 * Rules for a flow's static headers (ARCHITECTURE.md §10). Used when a flow is published and
 * again when a request is planned.
 *
 * - Names are RFC 9110 tokens and compared case-insensitively; a name may appear once.
 * - Hop-by-hop and transport headers are set by the HTTP client, never by a flow:
 *   Connection, Content-Length, Host, Keep-Alive, Proxy-Connection, TE, Trailer,
 *   Transfer-Encoding, Upgrade, Expect.
 * - Authentication goes through a vault credential: Authorization, Proxy-Authorization and
 *   Cookie are rejected, and so is the header an API-key credential uses.
 * - Headers the plugin sets itself are reserved: X-Webhook-Craft-Delivery-Id,
 *   X-Webhook-Craft-Event-Id, and the receiver idempotency header when one is configured.
 * - Content-Type follows the body format; only a text body may set its own media type.
 * - Values are at most 2048 bytes, with no control characters other than tab.
 */
final class HeaderPolicy {

	public const MAX_VALUE_BYTES = 2048;

	public const DELIVERY_ID_HEADER = 'X-Webhook-Craft-Delivery-Id';

	public const EVENT_ID_HEADER = 'X-Webhook-Craft-Event-Id';

	private const NAME_PATTERN = "/^[!#$%&'*+.^_`|~0-9A-Za-z-]{1,256}\\z/";

	private const MEDIA_TYPE_PATTERN = '/^[a-z0-9!#$&^_.+-]+\\/[a-z0-9!#$&^_.+-]+(?:\\s*;\\s*charset=utf-8)?\\z/i';

	/**
	 * Lowercase names a flow may never set.
	 */
	private const FORBIDDEN = array(
		'connection',
		'content-length',
		'host',
		'keep-alive',
		'proxy-connection',
		'te',
		'trailer',
		'transfer-encoding',
		'upgrade',
		'expect',
		'authorization',
		'proxy-authorization',
		'cookie',
		'x-webhook-craft-delivery-id',
		'x-webhook-craft-event-id',
	);

	/**
	 * Why a header name the plugin will set for the flow is not acceptable, or null: the
	 * receiver-idempotency header. It must be a token, not a reserved or framing name, not
	 * `Content-Type`, and not one of the further reserved names (an API-key header).
	 *
	 * @param string $name     Name.
	 * @param array  $reserved Further reserved names.
	 * @phpstan-param list<string> $reserved
	 */
	public static function name_violation( string $name, array $reserved = array() ): ?string {
		if ( 1 !== preg_match( self::NAME_PATTERN, $name ) ) {
			return 'webhook_craft_invalid_header_name';
		}

		$lower = strtolower( $name );
		if ( 'content-type' === $lower || in_array( $lower, self::FORBIDDEN, true ) || in_array( $lower, array_map( 'strtolower', $reserved ), true ) ) {
			return 'webhook_craft_header_reserved';
		}

		return null;
	}

	/**
	 * The first violation among the headers, as a code and the index of the header at fault.
	 *
	 * @param list<array{string,string}> $headers     Name and value pairs, in order.
	 * @param string                     $body_format Body format.
	 * @param array                      $reserved    Further names the flow uses for itself:
	 *                                                the idempotency header, an API-key header.
	 * @phpstan-param list<string> $reserved
	 * @return array{string,int,string}|null Code, index and member (`name` or `value`).
	 */
	public static function violation( array $headers, string $body_format, array $reserved = array() ): ?array {
		$reserved = array_map( 'strtolower', $reserved );
		$seen     = array();

		foreach ( $headers as $index => $header ) {
			list( $name, $value ) = $header;
			$lower                = strtolower( $name );

			if ( 1 !== preg_match( self::NAME_PATTERN, $name ) ) {
				return array( 'webhook_craft_invalid_header_name', $index, 'name' );
			}

			if ( in_array( $lower, self::FORBIDDEN, true ) || in_array( $lower, $reserved, true ) ) {
				return array( 'webhook_craft_header_reserved', $index, 'name' );
			}

			if ( isset( $seen[ $lower ] ) ) {
				return array( 'webhook_craft_header_duplicate', $index, 'name' );
			}
			$seen[ $lower ] = true;

			if ( strlen( $value ) > self::MAX_VALUE_BYTES || 1 === preg_match( '/[\x00-\x08\x0A-\x1F\x7F]/', $value ) ) {
				return array( 'webhook_craft_invalid_header_value', $index, 'value' );
			}

			if ( 'content-type' === $lower && ( 'text' !== $body_format || 1 !== preg_match( self::MEDIA_TYPE_PATTERN, $value ) ) ) {
				return array( 'webhook_craft_content_type_not_allowed', $index, 'value' );
			}
		}

		return null;
	}
}
