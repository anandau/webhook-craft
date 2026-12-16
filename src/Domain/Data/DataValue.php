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
 * and keeps objects distinct from lists (ARCHITECTURE.md §5).
 *
 * Decimals are canonical strings so money never passes through floating point.
 * Datetimes are RFC3339 strings. Lists have contiguous zero-based indexes; object keys
 * are strings and keep insertion order.
 */
final class DataValue {

	private const DECIMAL_PATTERN  = '/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/';
	private const DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

	/**
	 * Value type, or null for the missing sentinel.
	 *
	 * @var ValueType|null
	 */
	private ?ValueType $type;

	/**
	 * Raw PHP payload. For lists: list<DataValue>. For objects: array<string, DataValue>.
	 *
	 * @var string|int|bool|array<int|string, DataValue>|null
	 */
	private string|int|bool|array|null $raw;

	/**
	 * Constructor.
	 *
	 * @param ValueType|null                                    $type Type, or null for missing.
	 * @param string|int|bool|array<int|string, DataValue>|null $raw  Raw value.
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
	 * Integer value. Zero is a valid, non-missing value.
	 *
	 * @param int $value Value.
	 */
	public static function integer( int $value ): self {
		return new self( ValueType::INTEGER, $value );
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
	 * Scale is preserved exactly ("849.00" is not normalized to "849").
	 *
	 * @param string $value Canonical decimal string.
	 * @throws InvalidArgumentException When the string is not a canonical decimal.
	 */
	public static function decimal( string $value ): self {
		if ( 1 !== preg_match( self::DECIMAL_PATTERN, $value ) || '-0' === $value ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_decimal' );
		}

		return new self( ValueType::DECIMAL, $value );
	}

	/**
	 * Datetime value from an RFC3339 string with an explicit offset.
	 *
	 * @param string $value RFC3339 datetime.
	 * @throws InvalidArgumentException When the string is not RFC3339.
	 */
	public static function datetime( string $value ): self {
		if ( 1 !== preg_match( self::DATETIME_PATTERN, $value ) ) {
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

		self::assert_members( $items );

		return new self( ValueType::LIST, $items );
	}

	/**
	 * Object value. An empty object is valid and distinct from an empty list.
	 *
	 * Missing members are rejected: omission is decided by the compiler's missing-value
	 * policy, never by storing a missing sentinel inside an object.
	 *
	 * @param array<string, DataValue> $entries Ordered entries keyed by string.
	 * @throws InvalidArgumentException When a key is not a string or a member is invalid.
	 */
	public static function object_of( array $entries ): self {
		foreach ( array_keys( $entries ) as $key ) {
			// PHP converts numeric-string array keys to integers, which would lose the object key type.
			if ( ! is_string( $key ) ) {
				throw new InvalidArgumentException( 'webhook_craft_object_key_not_string' );
			}
		}

		self::assert_members( $entries );

		return new self( ValueType::OBJECT, $entries );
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
	 * Raw value: string, int, bool, null, list<DataValue> or array<string, DataValue>.
	 *
	 * @return string|int|bool|array<int|string, DataValue>|null
	 * @throws LogicException When called on the missing sentinel.
	 */
	public function raw(): string|int|bool|array|null {
		if ( null === $this->type ) {
			throw new LogicException( 'webhook_craft_missing_has_no_value' );
		}

		return $this->raw;
	}

	/**
	 * Strict structural equality: type and value must match; decimals compare by exact string.
	 *
	 * @param DataValue $other Other value.
	 */
	public function equals( DataValue $other ): bool {
		if ( $this->type !== $other->type ) {
			return false;
		}

		if ( ! is_array( $this->raw ) || ! is_array( $other->raw ) ) {
			return $this->raw === $other->raw;
		}

		if ( array_keys( $this->raw ) !== array_keys( $other->raw ) ) {
			return false;
		}

		foreach ( $this->raw as $key => $member ) {
			if ( ! $member->equals( $other->raw[ $key ] ) ) {
				return false;
			}
		}

		return true;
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
