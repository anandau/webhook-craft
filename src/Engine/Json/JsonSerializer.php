<?php
/**
 * Typed JSON serializer.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Json;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * Writes DataValue trees as compact JSON (ADR-0008, ADR-0009).
 *
 * Objects are written from their ordered entries, so `{}` stays `{}`, numeric-string keys
 * stay strings and order is kept. Integers are written exactly; decimals and datetimes are
 * JSON strings; output-only `json_number` values (ADR-0010) are bare number tokens with their
 * exact digits, and only the payload serializer accepts them; nothing passes through a PHP float or `json_encode()`. The missing sentinel,
 * invalid UTF-8, excess depth and output beyond the byte limit are rejected.
 */
final class JsonSerializer {

	/**
	 * Constructor.
	 *
	 * @param int  $max_bytes          Maximum output size in bytes.
	 * @param int  $max_depth          Maximum container nesting depth.
	 * @param bool $allow_json_numbers Whether output-only `json_number` values may be written
	 *                                 (outbound payloads only, ADR-0010).
	 * @throws InvalidArgumentException When a limit is not positive.
	 */
	public function __construct(
		private readonly int $max_bytes,
		private readonly int $max_depth,
		private readonly bool $allow_json_numbers = false
	) {
		if ( $max_bytes < 1 || $max_depth < 1 ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_serializer_limits' );
		}
	}

	/**
	 * Serializer for outbound payloads (512 KiB encoded body, §7.2).
	 */
	public static function for_payloads(): self {
		return new self( FlowSchema::MAX_BODY_BYTES, FlowSchema::MAX_JSON_DEPTH, true );
	}

	/**
	 * Serializer for flow configuration (256 KiB, §7.2).
	 */
	public static function for_configuration(): self {
		return new self( FlowSchema::MAX_CONFIG_BYTES, FlowSchema::MAX_JSON_DEPTH );
	}

	/**
	 * Serializes a value.
	 *
	 * @param DataValue $value Value.
	 * @throws JsonEncodeException When the value cannot be serialized within the limits.
	 */
	public function serialize( DataValue $value ): string {
		$output = '';
		$this->write( $value, Path::root(), 1, $output );

		return $output;
	}

	/**
	 * Appends one value.
	 *
	 * @param DataValue $value  Value.
	 * @param Path      $path   Location, for errors.
	 * @param int       $depth  Depth of this value.
	 * @param string    $output Output buffer.
	 * @throws JsonEncodeException When invalid or too large.
	 */
	private function write( DataValue $value, Path $path, int $depth, string &$output ): void {
		if ( $value->is_missing() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonEncodeException( 'webhook_craft_json_missing_value', $path->to_pointer() );
		}

		// Every value, scalar or container, has the depth of its nesting level (root = 1).
		if ( $depth > $this->max_depth ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonEncodeException( 'webhook_craft_json_too_deep', $path->to_pointer() );
		}

		$type = $value->type();

		if ( ValueType::LIST === $type || ValueType::OBJECT === $type ) {
			if ( ValueType::LIST === $type ) {
				$this->append( '[', $path, $output );
				foreach ( $value->list_items() as $index => $item ) {
					if ( $index > 0 ) {
						$this->append( ',', $path, $output );
					}
					$this->write( $item, $path->with( $index ), $depth + 1, $output );
				}
				$this->append( ']', $path, $output );

				return;
			}

			$this->append( '{', $path, $output );
			foreach ( $value->object_entries() as $index => $entry ) {
				// A malformed key is reported at its parent: the pointer itself must stay
				// valid UTF-8 so the error can always be encoded.
				self::assert_utf8( $entry[0], $path );

				$member_path = $path->with( $entry[0] );
				$separator   = $index > 0 ? ',' : '';
				$this->reserve( strlen( $separator ) + strlen( $entry[0] ) + 3, $member_path, $output );
				$this->append( $separator . $this->quote( $entry[0], $member_path ) . ':', $member_path, $output );
				$this->write( $entry[1], $member_path, $depth + 1, $output );
			}
			$this->append( '}', $path, $output );

			return;
		}

		$raw = $value->raw();

		if ( ValueType::JSON_NUMBER === $type ) {
			// Canonical decimal text is already a valid JSON number token (no exponent, no
			// leading zeros, no negative zero), so it is written as it is.
			if ( ! $this->allow_json_numbers || ! is_string( $raw ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonEncodeException( 'webhook_craft_json_number_not_allowed', $path->to_pointer() );
			}
			$this->append( $raw, $path, $output );

			return;
		}

		if ( ValueType::NULL === $type ) {
			$this->append( 'null', $path, $output );

			return;
		}

		if ( is_bool( $raw ) ) {
			$this->append( $raw ? 'true' : 'false', $path, $output );

			return;
		}

		if ( is_int( $raw ) ) {
			$this->append( (string) $raw, $path, $output );

			return;
		}

		if ( is_string( $raw ) ) {
			// Strings, decimals (canonical text) and datetimes (RFC3339 text). The unescaped
			// length is a lower bound, so oversized text is rejected before it is copied.
			$this->reserve( strlen( $raw ) + 2, $path, $output );
			$this->append( $this->quote( $raw, $path ), $path, $output );

			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
		throw new JsonEncodeException( 'webhook_craft_json_unsupported_value', $path->to_pointer() );
	}

	/**
	 * Appends text, enforcing the byte limit.
	 *
	 * @param string $text   Text.
	 * @param Path   $path   Location, for errors.
	 * @param string $output Output buffer.
	 * @throws JsonEncodeException When the limit is exceeded.
	 */
	private function append( string $text, Path $path, string &$output ): void {
		if ( strlen( $output ) + strlen( $text ) > $this->max_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonEncodeException( 'webhook_craft_json_too_large', $path->to_pointer() );
		}

		$output .= $text;
	}

	/**
	 * Rejects output that would exceed the limit before any text is built.
	 *
	 * @param int    $bytes  Minimum bytes about to be written.
	 * @param Path   $path   Location, for errors.
	 * @param string $output Output buffer.
	 * @throws JsonEncodeException When the limit would be exceeded.
	 */
	private function reserve( int $bytes, Path $path, string $output ): void {
		if ( strlen( $output ) + $bytes > $this->max_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonEncodeException( 'webhook_craft_json_too_large', $path->to_pointer() );
		}
	}

	/**
	 * Quotes and escapes a UTF-8 string per RFC 8259.
	 *
	 * Escapes the quote, backslash and C0 controls; also escapes U+2028 and U+2029 so the
	 * output is safe inside JavaScript. Other characters are written as UTF-8, unescaped.
	 *
	 * @param string $text Text.
	 * @param Path   $path Location, for errors.
	 * @throws JsonEncodeException When the text is not valid UTF-8.
	 */
	private function quote( string $text, Path $path ): string {
		self::assert_utf8( $text, $path );

		return '"' . strtr( $text, self::escapes() ) . '"';
	}

	/**
	 * Rejects text that is not valid UTF-8.
	 *
	 * @param string $text Text.
	 * @param Path   $path Location, for errors; never includes the text itself.
	 * @throws JsonEncodeException When the text is not valid UTF-8.
	 */
	private static function assert_utf8( string $text, Path $path ): void {
		if ( 1 !== preg_match( '//u', $text ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonEncodeException( 'webhook_craft_json_invalid_utf8', $path->to_pointer() );
		}
	}

	/**
	 * Escape table.
	 *
	 * @return array<string, string>
	 */
	private static function escapes(): array {
		static $map = null;

		if ( null === $map ) {
			$map = array(
				'"'        => '\\"',
				'\\'       => '\\\\',
				"\x08"     => '\\b',
				"\x0c"     => '\\f',
				"\n"       => '\\n',
				"\r"       => '\\r',
				"\t"       => '\\t',
				"\u{2028}" => '\\u2028',
				"\u{2029}" => '\\u2029',
			);

			for ( $code = 0; $code < 0x20; $code++ ) {
				$character = chr( $code );
				if ( ! isset( $map[ $character ] ) ) {
					$map[ $character ] = sprintf( '\\u%04x', $code );
				}
			}
		}

		return $map;
	}
}
