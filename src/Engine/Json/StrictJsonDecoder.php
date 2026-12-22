<?php
/**
 * Strict, bounded JSON decoder.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Json;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * RFC 8259 JSON decoder that produces typed DataValue trees (ADR-0011).
 *
 * Unlike ext/json it rejects duplicate object keys at any depth, keeps every object key as a
 * string, keeps `{}` and `[]` distinct, accepts integers only (no fraction, no exponent, no
 * `-0`) within a configured range, and enforces byte, depth and value-count limits before
 * and during parsing. It never normalizes or truncates input. Errors are stable codes with a
 * byte offset.
 *
 * Depth: the document root is depth 1 and every value, scalar or container, has the depth of
 * its nesting level (shared with JsonSerializer and JsonLimits).
 */
final class StrictJsonDecoder {

	/**
	 * Characters that end a run of plain string content: quote, backslash and C0 controls.
	 */
	private const STRING_STOP = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

	private const WHITESPACE = " \t\n\r";

	private const NUMBER_PATTERN = '/\G-?(?:0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?/';

	private const SIMPLE_ESCAPES = array(
		'"'  => '"',
		'\\' => '\\',
		'/'  => '/',
		'b'  => "\x08",
		'f'  => "\x0c",
		'n'  => "\n",
		'r'  => "\r",
		't'  => "\t",
	);

	/**
	 * Input being decoded.
	 *
	 * @var string
	 */
	private string $text = '';

	/**
	 * Input length in bytes.
	 *
	 * @var int
	 */
	private int $length = 0;

	/**
	 * Current byte offset.
	 *
	 * @var int
	 */
	private int $position = 0;

	/**
	 * Values decoded so far.
	 *
	 * @var int
	 */
	private int $values = 0;

	/**
	 * Constructor.
	 *
	 * @param int $max_bytes   Maximum input size in bytes.
	 * @param int $max_depth   Maximum container nesting depth.
	 * @param int $max_values  Maximum number of values (scalars and containers).
	 * @param int $min_integer Smallest accepted integer.
	 * @param int $max_integer Largest accepted integer.
	 * @throws InvalidArgumentException When a limit is not positive or the range is empty.
	 */
	public function __construct(
		private readonly int $max_bytes,
		private readonly int $max_depth,
		private readonly int $max_values,
		private readonly int $min_integer,
		private readonly int $max_integer
	) {
		if ( $max_bytes < 1 || $max_depth < 1 || $max_values < 1 || $min_integer > $max_integer ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_decoder_limits' );
		}
	}

	/**
	 * Decoder for flow configuration and imports: ADR-0009 safe integers and FlowSchema limits.
	 *
	 * The byte limit here is the raw-input guard (1 MiB); the 256 KiB configuration limit is
	 * applied by FlowValidator to the canonical serialization, the same for every entry point.
	 */
	public static function for_configuration(): self {
		return new self(
			FlowSchema::MAX_CONFIG_INPUT_BYTES,
			FlowSchema::MAX_JSON_DEPTH,
			FlowSchema::MAX_JSON_VALUES,
			FlowSchema::MIN_SAFE_JSON_INTEGER,
			FlowSchema::MAX_SAFE_JSON_INTEGER
		);
	}

	/**
	 * Decodes one JSON text.
	 *
	 * @param string $json JSON text.
	 * @throws JsonDecodeException When the input is rejected.
	 */
	public function decode( string $json ): DataValue {
		if ( strlen( $json ) > $this->max_bytes ) {
			throw new JsonDecodeException( 'webhook_craft_json_too_large', 0 );
		}

		if ( 1 !== preg_match( '//u', $json ) ) {
			throw new JsonDecodeException( 'webhook_craft_json_invalid_utf8', 0 );
		}

		$this->text     = $json;
		$this->length   = strlen( $json );
		$this->position = 0;
		$this->values   = 0;

		try {
			$this->skip_whitespace();
			$value = $this->parse_value( 1 );
			$this->skip_whitespace();

			if ( $this->position !== $this->length ) {
				throw new JsonDecodeException( 'webhook_craft_json_trailing_content', $this->position );
			}

			return $value;
		} finally {
			$this->text   = '';
			$this->length = 0;
		}
	}

	/**
	 * Parses any value at the current position.
	 *
	 * @param int $depth Depth of the value being parsed (1 for the document).
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_value( int $depth ): DataValue {
		if ( $depth > $this->max_depth ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_too_deep', $this->position );
		}

		++$this->values;
		if ( $this->values > $this->max_values ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_too_many_values', $this->position );
		}

		if ( $this->position >= $this->length ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_unexpected_end', $this->position );
		}

		$character = $this->text[ $this->position ];

		if ( '{' === $character ) {
			return $this->parse_object( $depth );
		}

		if ( '[' === $character ) {
			return $this->parse_list( $depth );
		}

		if ( '"' === $character ) {
			return DataValue::string( $this->parse_string() );
		}

		if ( '-' === $character || self::is_digit( $character ) ) {
			return $this->parse_number();
		}

		foreach ( array( 'true', 'false', 'null' ) as $literal ) {
			if ( substr( $this->text, $this->position, strlen( $literal ) ) === $literal ) {
				$this->position += strlen( $literal );

				if ( 'null' === $literal ) {
					return DataValue::null();
				}

				return DataValue::boolean( 'true' === $literal );
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
		throw new JsonDecodeException( 'webhook_craft_json_unexpected_character', $this->position );
	}

	/**
	 * Parses an object; the current character is `{`.
	 *
	 * @param int $depth Depth of the object.
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_object( int $depth ): DataValue {
		++$this->position;
		$this->skip_whitespace();

		$entries = array();
		$seen    = array();

		if ( '}' === $this->peek() ) {
			++$this->position;

			return DataValue::object_from_entries( $entries );
		}

		while ( true ) {
			$this->skip_whitespace();
			if ( '"' !== $this->peek() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_expected_key', $this->position );
			}

			$key_offset = $this->position;
			$key        = $this->parse_string();

			// Numeric-string keys share a PHP array slot with their integer form, which is
			// exactly the identity needed to detect a repeated key.
			if ( isset( $seen[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_duplicate_key', $key_offset );
			}
			$seen[ $key ] = true;

			$this->skip_whitespace();
			if ( ':' !== $this->peek() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_expected_colon', $this->position );
			}
			++$this->position;
			$this->skip_whitespace();

			$entries[] = array( $key, $this->parse_value( $depth + 1 ) );

			$this->skip_whitespace();
			$next = $this->peek();
			if ( ',' === $next ) {
				++$this->position;
				continue;
			}

			if ( '}' === $next ) {
				++$this->position;
				break;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_expected_comma_or_end', $this->position );
		}

		return DataValue::object_from_entries( $entries );
	}

	/**
	 * Parses a list; the current character is `[`.
	 *
	 * @param int $depth Depth of the list.
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_list( int $depth ): DataValue {
		++$this->position;
		$this->skip_whitespace();

		$items = array();

		if ( ']' === $this->peek() ) {
			++$this->position;

			return DataValue::list_of( $items );
		}

		while ( true ) {
			$this->skip_whitespace();
			$items[] = $this->parse_value( $depth + 1 );

			$this->skip_whitespace();
			$next = $this->peek();
			if ( ',' === $next ) {
				++$this->position;
				continue;
			}

			if ( ']' === $next ) {
				++$this->position;
				break;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_expected_comma_or_end', $this->position );
		}

		return DataValue::list_of( $items );
	}

	/**
	 * Parses a string; the current character is `"`. Returns the decoded UTF-8 text.
	 *
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_string(): string {
		++$this->position;
		$result = '';

		while ( true ) {
			$span            = strcspn( $this->text, self::STRING_STOP, $this->position );
			$result         .= substr( $this->text, $this->position, $span );
			$this->position += $span;

			if ( $this->position >= $this->length ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_unterminated_string', $this->position );
			}

			$character = $this->text[ $this->position ];

			if ( '"' === $character ) {
				++$this->position;

				return $result;
			}

			if ( '\\' === $character ) {
				$result .= $this->parse_escape();
				continue;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_control_character', $this->position );
		}
	}

	/**
	 * Parses an escape sequence; the current character is a backslash.
	 *
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_escape(): string {
		$start = $this->position;
		++$this->position;

		if ( $this->position >= $this->length ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_unterminated_string', $this->position );
		}

		$character = $this->text[ $this->position ];
		++$this->position;

		if ( isset( self::SIMPLE_ESCAPES[ $character ] ) ) {
			return self::SIMPLE_ESCAPES[ $character ];
		}

		if ( 'u' !== $character ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_invalid_escape', $start );
		}

		$code_point = $this->read_hex4( $start );

		if ( $code_point >= 0xDC00 && $code_point <= 0xDFFF ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_invalid_surrogate', $start );
		}

		if ( $code_point >= 0xD800 && $code_point <= 0xDBFF ) {
			if ( '\\u' !== substr( $this->text, $this->position, 2 ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_invalid_surrogate', $start );
			}

			$this->position += 2;
			$low             = $this->read_hex4( $start );
			if ( $low < 0xDC00 || $low > 0xDFFF ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new JsonDecodeException( 'webhook_craft_json_invalid_surrogate', $start );
			}

			$code_point = 0x10000 + ( ( $code_point - 0xD800 ) << 10 ) + ( $low - 0xDC00 );
		}

		return self::utf8( $code_point );
	}

	/**
	 * Reads four hexadecimal digits.
	 *
	 * @param int $escape_offset Offset of the escape, for errors.
	 * @throws JsonDecodeException When the digits are invalid.
	 */
	private function read_hex4( int $escape_offset ): int {
		$hex = substr( $this->text, $this->position, 4 );
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{4}\z/', $hex ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_invalid_escape', $escape_offset );
		}

		$this->position += 4;

		return intval( $hex, 16 );
	}

	/**
	 * Parses an integer; fractions, exponents, `-0` and out-of-range values are rejected.
	 *
	 * @throws JsonDecodeException When invalid.
	 */
	private function parse_number(): DataValue {
		$start = $this->position;

		if ( 1 !== preg_match( self::NUMBER_PATTERN, $this->text, $match, PREG_UNMATCHED_AS_NULL, $start ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_invalid_number', $start );
		}

		$this->position += strlen( $match[0] );

		// "01" stops after "0"; a digit right after a number is malformed, not two tokens.
		if ( $this->position < $this->length && self::is_digit( $this->text[ $this->position ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_invalid_number', $start );
		}

		if ( null !== $match[1] || null !== $match[2] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_number_not_integer', $start );
		}

		if ( '-0' === $match[0] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_negative_zero', $start );
		}

		try {
			$value = DataValue::integer_from_string( $match[0] );
		} catch ( InvalidArgumentException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_number_out_of_range', $start );
		}

		$integer = $value->raw();
		if ( ! is_int( $integer ) || $integer < $this->min_integer || $integer > $this->max_integer ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
			throw new JsonDecodeException( 'webhook_craft_json_number_out_of_range', $start );
		}

		return $value;
	}

	/**
	 * Current character, or "" at the end.
	 */
	private function peek(): string {
		return $this->position < $this->length ? $this->text[ $this->position ] : '';
	}

	/**
	 * Skips JSON whitespace (space, tab, line feed, carriage return).
	 */
	private function skip_whitespace(): void {
		$this->position += strspn( $this->text, self::WHITESPACE, $this->position );
	}

	/**
	 * Whether a one-byte string is an ASCII digit.
	 *
	 * @param string $character Character.
	 */
	private static function is_digit( string $character ): bool {
		return 1 === strlen( $character ) && $character >= '0' && $character <= '9';
	}

	/**
	 * Encodes a Unicode scalar value as UTF-8 without the mbstring extension.
	 *
	 * @param int $code_point Code point (not a surrogate).
	 */
	private static function utf8( int $code_point ): string {
		if ( $code_point < 0x80 ) {
			return chr( $code_point );
		}

		if ( $code_point < 0x800 ) {
			return chr( 0xC0 | ( $code_point >> 6 ) ) . chr( 0x80 | ( $code_point & 0x3F ) );
		}

		if ( $code_point < 0x10000 ) {
			return chr( 0xE0 | ( $code_point >> 12 ) )
				. chr( 0x80 | ( ( $code_point >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $code_point & 0x3F ) );
		}

		return chr( 0xF0 | ( $code_point >> 18 ) )
			. chr( 0x80 | ( ( $code_point >> 12 ) & 0x3F ) )
			. chr( 0x80 | ( ( $code_point >> 6 ) & 0x3F ) )
			. chr( 0x80 | ( $code_point & 0x3F ) );
	}
}
