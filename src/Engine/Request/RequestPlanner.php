<?php
/**
 * Request planner.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Payload\CompilationResult;

/**
 * Turns a valid definition and its matched compilation into the request to freeze
 * (ARCHITECTURE.md §10). Pure: no network, no clock, no WordPress.
 *
 * The URL and header policies are checked again here, because the catalog and the policies
 * may be stricter than when the flow was published. Query values are encoded once with
 * RFC 3986 rules and appended to the static URL; the body is encoded once for its format.
 */
final class RequestPlanner {

	/**
	 * Longest URL a plan may hold, query included.
	 */
	public const MAX_URL_BYTES = 8192;

	/**
	 * Plans the request.
	 *
	 * @param DataValue         $definition Valid definition.
	 * @param CompilationResult $result     Matched compilation.
	 * @param array             $reserved   Header names the credential uses (an API-key header).
	 * @phpstan-param list<string> $reserved
	 * @throws RequestPlanException When the request cannot be planned.
	 */
	public static function plan( DataValue $definition, CompilationResult $result, array $reserved = array() ): RequestPlan {
		$violation = self::policy_violation( $definition, $reserved );
		if ( null !== $violation ) {
			RequestPlanException::raise( $violation[0], $violation[1] );
		}

		$destination = $definition->object_get( 'destination' );
		$url         = self::text( $destination->object_get( 'url' ) );
		$method      = self::text( $destination->object_get( 'method' ) );
		$body_format = self::text( $destination->object_get( 'body_format' ) );
		$headers     = self::headers( $destination );

		$parameters = array();
		foreach ( $result->query() as $index => $parameter ) {
			$value = BodySerializer::scalar_text( $parameter[1] );
			if ( null === $value ) {
				RequestPlanException::raise( 'webhook_craft_query_value_not_scalar', '/destination/query/' . $index . '/value' );
			}
			$parameters[] = array( $parameter[0], $value );
		}

		$full_url = UrlPolicy::with_query( $url, $parameters );
		if ( strlen( $full_url ) > self::MAX_URL_BYTES ) {
			RequestPlanException::raise( 'webhook_craft_url_too_long', '/destination/query' );
		}

		$body           = 'GET' === $method ? null : BodySerializer::encode( $body_format, $result->payload() );
		$authentication = $destination->object_get( 'authentication' );
		$type           = self::text( $authentication->object_get( 'type' ) );
		$timeout        = $destination->object_get( 'timeout_seconds' )->raw();

		// A text body may carry its own media type; it replaces the default and is not sent twice.
		$content_type = null === $body ? null : $body[1];
		foreach ( $headers as $index => $header ) {
			if ( 'content-type' === strtolower( $header[0] ) ) {
				$content_type = null === $body ? null : $header[1];
				unset( $headers[ $index ] );
			}
		}

		return new RequestPlan(
			$method,
			$full_url,
			array_values( $headers ),
			$content_type,
			null === $body ? null : $body[0],
			$type,
			'none' === $type ? null : self::text( $authentication->object_get( 'credential' ) ),
			is_int( $timeout ) ? $timeout : 15
		);
	}

	/**
	 * The first endpoint or header policy violation of a valid definition, as a code and a
	 * JSON Pointer; null when there is none. Checked on publish and again when planning.
	 *
	 * @param DataValue $definition Valid definition.
	 * @param array     $reserved   Header names the credential uses (an API-key header).
	 * @phpstan-param list<string> $reserved
	 * @return array{string,string}|null
	 */
	public static function policy_violation( DataValue $definition, array $reserved = array() ): ?array {
		$destination = $definition->object_get( 'destination' );

		$url_violation = UrlPolicy::violation( self::text( $destination->object_get( 'url' ) ) );
		if ( null !== $url_violation ) {
			return array( $url_violation, '/destination/url' );
		}

		$query = $destination->object_get( 'query' );
		$keys  = array();
		foreach ( $query->is_missing() ? array() : $query->list_items() as $parameter ) {
			$keys[] = self::text( $parameter->object_get( 'key' ) );
		}

		$collision = UrlPolicy::colliding_key( self::text( $destination->object_get( 'url' ) ), $keys );
		if ( null !== $collision ) {
			return array( 'webhook_craft_query_key_ambiguous', '/destination/query/' . $collision . '/key' );
		}

		$idempotency = $definition->object_get( 'delivery' )->object_get( 'receiver_idempotency' );
		if ( ! $idempotency->is_missing() ) {
			$header = self::text( $idempotency->object_get( 'header' ) );

			$header_violation = HeaderPolicy::name_violation( $header, $reserved );
			if ( null !== $header_violation ) {
				return array( $header_violation, '/delivery/receiver_idempotency/header' );
			}

			$reserved[] = $header;
		}

		$header_violation = HeaderPolicy::violation( self::headers( $destination ), self::text( $destination->object_get( 'body_format' ) ), $reserved );
		if ( null !== $header_violation ) {
			return array( $header_violation[0], '/destination/headers/' . $header_violation[1] . '/' . $header_violation[2] );
		}

		return null;
	}

	/**
	 * Static headers as name and value pairs.
	 *
	 * @param DataValue $destination Destination.
	 * @return list<array{string,string}>
	 */
	private static function headers( DataValue $destination ): array {
		$headers = array();
		$members = $destination->object_get( 'headers' );
		foreach ( $members->is_missing() ? array() : $members->list_items() as $header ) {
			$headers[] = array( self::text( $header->object_get( 'name' ) ), self::text( $header->object_get( 'value' ) ) );
		}

		return $headers;
	}

	/**
	 * A string member, or an empty string.
	 *
	 * @param DataValue $value Value.
	 */
	private static function text( DataValue $value ): string {
		$raw = $value->is_missing() ? null : $value->raw();

		return is_string( $raw ) ? $raw : '';
	}
}
