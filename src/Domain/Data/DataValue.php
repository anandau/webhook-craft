<?php
/**
 * Typed data value.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

use InvalidArgumentException;
use LogicException;

/**
 * Immutable typed value that keeps missing, null, empty string, false and zero distinct,
 * and keeps objects distinct from lists (ARCHITECTURE.md §5, ADR-0008, ADR-0009).
 *
 * Representation contract:
 *
 * - Objects are an ordered list of `[string key, DataValue]` entries, never a PHP
 *   associative array. PHP turns numeric-string array keys such as "1042" into integers;
 *   holding keys inside list entries keeps every key a string, keeps insertion order and
 *   keeps `{}` distinct from `[]`.
 * - Lists are `list<DataValue>`.
 * - Integers are PHP integers. Fractional numbers are never floats: they are canonical
 *   decimal strings, so money never passes through floating point.
 * - Datetimes are strictly validated RFC3339 strings, kept exactly as given.
 */
final class DataValue {

	private const DECIMAL_PATTERN       = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?\z/';
	private const NEGATIVE_ZERO_PATTERN = '/^-0(\.0+)?\z/';
	private const INTEGER_PATTERN       = '/^-?(0|[1-9][0-9]*)\z/';
	private const DATETIME_PATTERN      = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,9})?(?:Z|([+-])([0-9]{2}):([0-9]{2}))\z/';

	/**
	 * Value type, or null for the missing sentinel.
	 *
	 * @var ValueType|null
	 */
	private readonly ?ValueType $type;

	/**
	 * Raw payload. Lists hold list<DataValue>; objects hold list<array{0: string, 1: DataValue}>.
	 *
	 * @var string|int|bool|list<DataValue>|list<array{0: string, 1: DataValue}>|null
	 */
	private readonly string|int|bool|array|null $raw;

	/**
	 * Constructor.
	 *
	 * @param ValueType|null             $type Type, or null for missing.
	 * @param string|int|bool|array|null $raw  Raw value, validated by the factories.
	 *
	 * @phpstan-param string|int|bool|list<DataValue>|list<array{0: string, 1: DataValue}>|null $raw
	 */
	private function __construct( ?ValueType $type, string|int|bool|array|null $raw ) {
		$this->type = $type;
		$this->raw  = $raw;
	}

	/**
	 * The missing sentinel: a referenced value that does not exist. Never serialized.
	 */
	public static function missing(): self {
		return new self( null, null );
	}

	/**
	 * Explicit JSON null.
	 */
	public static function null(): self {
		return new self( ValueType::NULL, null );
	}

	/**
	 * String value. The empty string is a valid, non-missing value.
	 *
	 * @param string $value Value.
	 */
	public static function string( string $value ): self {
		return new self( ValueType::STRING, $value );
	}

	/**
	 * Integer value over the full PHP integer range. Zero is a valid, non-missing value.
	 *
	 * @param int $value Value.
	 */
	public static function integer( int $value ): self {
		return new self( ValueType::INTEGER, $value );
	}

	/**
	 * Integer value parsed strictly from its canonical decimal form, such as "1042" or "-7".
	 *
	 * Leading zeros, signs other than a single "-", "-0", whitespace, exponents and values
	 * outside the PHP integer range are rejected instead of being cast or clamped.
	 *
	 * @param string $value Canonical integer string.
	 * @throws InvalidArgumentException When the string is not canonical or overflows.
	 */
	public static function integer_from_string( string $value ): self {
		if ( 1 !== preg_match( self::INTEGER_PATTERN, $value ) || '-0' === $value ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_integer' );
		}

		$integer = (int) $value;

		// PHP saturates out-of-range strings at PHP_INT_MAX / PHP_INT_MIN, so an overflow
		// never round-trips to the original text.
		if ( (string) $integer !== $value ) {
			throw new InvalidArgumentException( 'webhook_craft_integer_overflow' );
		}

		return new self( ValueType::INTEGER, $integer );
	}

	/**
	 * Boolean value. False is a valid, non-missing value.
	 *
	 * @param bool $value Value.
	 */
	public static function boolean( bool $value ): self {
		return new self( ValueType::BOOLEAN, $value );
	}

	/**
	 * Decimal value from a canonical decimal string such as "849.00" or "-0.5".
	 *
	 * Scale is preserved exactly ("849.00" is not normalized to "849"). Negative zero at any
	 * scale ("-0", "-0.00") is rejected rather than normalized.
	 *
	 * @param string $value Canonical decimal string.
	 * @throws InvalidArgumentException When the string is not a canonical decimal.
	 */
	public static function decimal( string $value ): self {
		if ( 1 !== preg_match( self::DECIMAL_PATTERN, $value ) || 1 === preg_match( self::NEGATIVE_ZERO_PATTERN, $value ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_decimal' );
		}

		return new self( ValueType::DECIMAL, $value );
	}

	/**
	 * Output-only JSON number (ADR-0010) from canonical decimal or integer text, such as
	 * "849.00" or "-12". The payload serializer writes the text as a bare number token with
	 * its exact digits; it never passes through a PHP float.
	 *
	 * @param string $value Canonical decimal or integer text; negative zero is rejected.
	 * @throws InvalidArgumentException When the string is not canonical.
	 */
	public static function json_number( string $value ): self {
		if ( 1 !== preg_match( self::DECIMAL_PATTERN, $value ) || 1 === preg_match( self::NEGATIVE_ZERO_PATTERN, $value ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_json_number' );
		}

		return new self( ValueType::JSON_NUMBER, $value );
	}

	/**
	 * Datetime value from a strictly valid RFC3339 date-time with an explicit offset.
	 *
	 * Supported: `YYYY-MM-DDTHH:MM:SS`, optional 1–9 fractional second digits, then `Z` or
	 * `+HH:MM` / `-HH:MM`. Calendar dates (including leap years), hours, minutes, seconds and
	 * offsets are range-checked. The string is kept exactly as given; nothing is normalized.
	 *
	 * Deliberately unsupported (ADR-0008): leap second 60, lowercase `t`/`z`, a space
	 * separator, year 0000, and the `-00:00` "unknown local offset" convention.
	 *
	 * @param string $value RFC3339 datetime.
	 * @throws InvalidArgumentException When the value is not a valid supported RFC3339 datetime.
	 */
	public static function datetime( string $value ): self {
		if ( 1 !== preg_match( self::DATETIME_PATTERN, $value, $parts, PREG_UNMATCHED_AS_NULL ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_datetime' );
		}

		$year   = intval( $parts[1] );
		$month  = intval( $parts[2] );
		$day    = intval( $parts[3] );
		$hour   = intval( $parts[4] );
		$minute = intval( $parts[5] );
		$second = intval( $parts[6] );

		$valid = $year >= 1
			&& checkdate( $month, $day, $year )
			&& $hour <= 23
			&& $minute <= 59
			&& $second <= 59;

		if ( $valid && null !== $parts[7] ) {
			$offset_hour   = intval( $parts[8] );
			$offset_minute = intval( $parts[9] );
			$valid         = $offset_hour <= 23
				&& $offset_minute <= 59
				&& ! ( '-' === $parts[7] && 0 === $offset_hour && 0 === $offset_minute );
		}

		if ( ! $valid ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_datetime' );
		}

		return new self( ValueType::DATETIME, $value );
	}

	/**
	 * List value. An empty list is valid and distinct from an empty object.
	 *
	 * @param array<int|string, DataValue> $items Items; must be a list.
	 * @throws InvalidArgumentException When items are not a contiguous list or contain missing values.
	 */
	public static function list_of( array $items ): self {
		if ( ! array_is_list( $items ) ) {
			throw new InvalidArgumentException( 'webhook_craft_list_not_contiguous' );
		}

		// Copied element by element, so a caller holding a reference to one of the given
		// slots cannot change the list after it was built (and validated).
		$copy = array();
		foreach ( $items as $item ) {
			$copy[] = $item;
		}

		self::assert_members( $copy );

		/**
		 * Validated above.
		 *
		 * @var list<DataValue> $copy
		 */
		return new self( ValueType::LIST, $copy );
	}

	/**
	 * Object value from ordered `[key, value]` entries: the lossless form used by decoders.
	 *
	 * Keys must be strings and unique. Any string is a valid key, including "", "0" and
	 * "1042". An empty entry list is `{}`, distinct from an empty list.
	 *
	 * @param array<int|string, mixed> $entries Ordered entries.
	 * @throws InvalidArgumentException When an entry is malformed, a key repeats or a member is invalid.
	 */
	public static function object_from_entries( array $entries ): self {
		if ( ! array_is_list( $entries ) ) {
			throw new InvalidArgumentException( 'webhook_craft_object_entries_not_list' );
		}

		$seen  = array();
		$clean = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || array( 0, 1 ) !== array_keys( $entry ) ) {
				throw new InvalidArgumentException( 'webhook_craft_object_entry_invalid' );
			}

			$key    = $entry[0];
			$member = $entry[1];
			if ( ! is_string( $key ) ) {
				throw new InvalidArgumentException( 'webhook_craft_object_entry_invalid' );
			}

			// Numeric-string keys collapse to the same PHP array slot as their integer form,
			// which is exactly the identity needed to detect a repeated key.
			if ( isset( $seen[ $key ] ) ) {
				throw new InvalidArgumentException( 'webhook_craft_object_key_duplicate' );
			}
			$seen[ $key ] = true;

			if ( ! $member instanceof self ) {
				throw new InvalidArgumentException( 'webhook_craft_member_not_data_value' );
			}

			if ( $member->is_missing() ) {
				throw new InvalidArgumentException( 'webhook_craft_member_missing' );
			}

			$clean[] = array( $key, $member );
		}

		return new self( ValueType::OBJECT, $clean );
	}

	/**
	 * Object value from a PHP map, for code-built objects.
	 *
	 * PHP has already converted canonical numeric-string keys ("0", "1042", "-5") to
	 * integers; they are converted back with their exact original text, so the conversion
	 * is lossless. Because PHP merged any duplicates before this call, decoders must use
	 * object_from_entries() to detect duplicate keys.
	 *
	 * Missing members are rejected: omission is decided by the compiler's missing-value
	 * policy, never by storing a missing sentinel inside an object.
	 *
	 * @param array<int|string, DataValue> $entries Ordered entries keyed by string or numeric key.
	 * @throws InvalidArgumentException When a member is invalid.
	 */
	public static function object_of( array $entries ): self {
		$pairs = array();
		foreach ( $entries as $key => $member ) {
			$pairs[] = array( (string) $key, $member );
		}

		return self::object_from_entries( $pairs );
	}

	/**
	 * Whether this is the missing sentinel.
	 */
	public function is_missing(): bool {
		return null === $this->type;
	}

	/**
	 * Value type.
	 *
	 * @throws LogicException When called on the missing sentinel.
	 */
	public function type(): ValueType {
		if ( null === $this->type ) {
			throw new LogicException( 'webhook_craft_missing_has_no_type' );
		}

		return $this->type;
	}

	/**
	 * Whether this is a list or an object.
	 */
	public function is_container(): bool {
		return ValueType::LIST === $this->type || ValueType::OBJECT === $this->type;
	}

	/**
	 * Raw value: string, int, bool or null for scalars, list<DataValue> for lists, and the
	 * ordered `[key, value]` entries for objects.
	 *
	 * @return string|int|bool|list<DataValue>|list<array{0: string, 1: DataValue}>|null
	 * @throws LogicException When called on the missing sentinel.
	 */
	public function raw(): string|int|bool|array|null {
		if ( null === $this->type ) {
			throw new LogicException( 'webhook_craft_missing_has_no_value' );
		}

		return $this->raw;
	}

	/**
	 * Ordered entries of an object.
	 *
	 * @return list<array{0: string, 1: DataValue}>
	 * @throws LogicException When this is not an object.
	 */
	public function object_entries(): array {
		if ( ValueType::OBJECT !== $this->type || ! is_array( $this->raw ) ) {
			throw new LogicException( 'webhook_craft_not_an_object' );
		}

		/**
		 * Object payloads always hold entries.
		 *
		 * @var list<array{0: string, 1: DataValue}> $entries
		 */
		$entries = $this->raw;

		return $entries;
	}

	/**
	 * Object keys in entry order; always strings.
	 *
	 * @return list<string>
	 * @throws LogicException When this is not an object.
	 */
	public function object_keys(): array {
		$keys = array();
		foreach ( $this->object_entries() as $entry ) {
			$keys[] = $entry[0];
		}

		return $keys;
	}

	/**
	 * Object member by exact key, or the missing sentinel when absent.
	 *
	 * @param string $key Key.
	 * @throws LogicException When this is not an object.
	 */
	public function object_get( string $key ): self {
		foreach ( $this->object_entries() as $entry ) {
			if ( $entry[0] === $key ) {
				return $entry[1];
			}
		}

		return self::missing();
	}

	/**
	 * Items of a list.
	 *
	 * @return list<DataValue>
	 * @throws LogicException When this is not a list.
	 */
	public function list_items(): array {
		if ( ValueType::LIST !== $this->type || ! is_array( $this->raw ) ) {
			throw new LogicException( 'webhook_craft_not_a_list' );
		}

		/**
		 * List payloads always hold items.
		 *
		 * @var list<DataValue> $items
		 */
		$items = $this->raw;

		return $items;
	}

	/**
	 * Strict structural equality: type and value must match; decimals compare by exact
	 * string; object entries compare by key text and order.
	 *
	 * @param DataValue $other Other value.
	 */
	public function equals( DataValue $other ): bool {
		if ( $this->type !== $other->type ) {
			return false;
		}

		if ( ValueType::LIST === $this->type ) {
			$mine   = $this->list_items();
			$theirs = $other->list_items();
			if ( count( $mine ) !== count( $theirs ) ) {
				return false;
			}
			foreach ( $mine as $index => $item ) {
				if ( ! $item->equals( $theirs[ $index ] ) ) {
					return false;
				}
			}

			return true;
		}

		if ( ValueType::OBJECT === $this->type ) {
			$mine   = $this->object_entries();
			$theirs = $other->object_entries();
			if ( count( $mine ) !== count( $theirs ) ) {
				return false;
			}
			foreach ( $mine as $index => $entry ) {
				if ( $entry[0] !== $theirs[ $index ][0] || ! $entry[1]->equals( $theirs[ $index ][1] ) ) {
					return false;
				}
			}

			return true;
		}

		return $this->raw === $other->raw;
	}

	/**
	 * Validates container members.
	 *
	 * @param array<int|string, mixed> $members Members.
	 * @throws InvalidArgumentException When a member is not a non-missing DataValue.
	 */
	private static function assert_members( array $members ): void {
		foreach ( $members as $member ) {
			if ( ! $member instanceof self ) {
				throw new InvalidArgumentException( 'webhook_craft_member_not_data_value' );
			}

			if ( $member->is_missing() ) {
				throw new InvalidArgumentException( 'webhook_craft_member_missing' );
			}
		}
	}
}
