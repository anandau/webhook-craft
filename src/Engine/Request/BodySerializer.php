<?php
/**
 * Body serializers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Json\JsonEncodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;

/**
 * Encodes a payload for a body format, once, into the exact bytes that are stored and sent
 * on every attempt (ARCHITECTURE.md §10).
 *
 * - `json`: the payload serializer (`application/json`).
 * - `form`: a flat object of scalars, `key=value` pairs joined with `&` and encoded with
 *   RFC 3986 rules (`application/x-www-form-urlencoded`). Nested values are rejected.
 * - `text`: a string payload as UTF-8 (`text/plain; charset=utf-8` unless the flow sets a
 *   text media type).
 * - `none`: no body.
 *
 * Scalars become text the same way in form bodies and query values: strings as they are,
 * numbers as their exact digits, booleans as `true` or `false`, datetimes as their RFC 3339
 * text, and null as an empty value.
 */
final class BodySerializer {

	public const JSON_TYPE = 'application/json';

	public const FORM_TYPE = 'application/x-www-form-urlencoded';

	public const TEXT_TYPE = 'text/plain; charset=utf-8';

	/**
	 * Body bytes and content type, or null for no body.
	 *
	 * @param string    $format  Body format.
	 * @param DataValue $payload Compiled payload.
	 * @return array{string,string}|null Body and content type.
	 * @throws RequestPlanException When the payload does not fit the format.
	 */
	public static function encode( string $format, DataValue $payload ): ?array {
		if ( 'none' === $format ) {
			return null;
		}

		if ( 'json' === $format ) {
			try {
				return array( JsonSerializer::for_payloads()->serialize( $payload ), self::JSON_TYPE );
			} catch ( JsonEncodeException $e ) {
				RequestPlanException::raise( 'webhook_craft_json_too_large' === $e->getMessage() ? 'webhook_craft_body_too_large' : 'webhook_craft_body_not_encodable', '/payload' );
			}
		}

		if ( 'form' === $format ) {
			if ( ValueType::OBJECT !== $payload->type() ) {
				RequestPlanException::raise( 'webhook_craft_form_body_not_flat', '/payload' );
			}

			// Percent-encoding can triple a value, so the encoded length is checked as it grows.
			$body = '';
			foreach ( $payload->object_entries() as $entry ) {
				$text = self::scalar_text( $entry[1] );
				if ( null === $text ) {
					RequestPlanException::raise( 'webhook_craft_form_body_not_flat', '/payload' );
				}

				$pair = ( '' === $body ? '' : '&' ) . rawurlencode( $entry[0] ) . '=' . rawurlencode( $text );
				if ( strlen( $pair ) > FlowSchema::MAX_BODY_BYTES - strlen( $body ) ) {
					RequestPlanException::raise( 'webhook_craft_body_too_large', '/payload' );
				}
				$body .= $pair;
			}

			return array( $body, self::FORM_TYPE );
		}

		if ( 'text' === $format ) {
			if ( ValueType::STRING !== $payload->type() ) {
				RequestPlanException::raise( 'webhook_craft_text_body_not_string', '/payload' );
			}

			$text = $payload->raw();
			$text = is_string( $text ) ? $text : '';
			if ( strlen( $text ) > FlowSchema::MAX_BODY_BYTES ) {
				RequestPlanException::raise( 'webhook_craft_body_too_large', '/payload' );
			}

			return array( $text, self::TEXT_TYPE );
		}

		RequestPlanException::raise( 'webhook_craft_invalid_body_format', '/destination/body_format' );
	}

	/**
	 * A scalar as text, or null for a container or a missing value.
	 *
	 * @param DataValue $value Value.
	 */
	public static function scalar_text( DataValue $value ): ?string {
		if ( $value->is_missing() || $value->is_container() ) {
			return null;
		}

		$raw = $value->raw();
		if ( is_bool( $raw ) ) {
			return $raw ? 'true' : 'false';
		}

		if ( is_int( $raw ) ) {
			return (string) $raw;
		}

		return is_string( $raw ) ? $raw : '';
	}
}
