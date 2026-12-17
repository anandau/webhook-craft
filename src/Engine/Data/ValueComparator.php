<?php
/**
 * Type-strict value comparison.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * Type-strict equality and ordering for condition operators (ARCHITECTURE.md §9). There is no
 * PHP loose comparison and no coercion: values of different types are never equal.
 *
 * - Decimals compare by exact value, regardless of scale (`"849.0"` equals `"849.00"`).
 * - Datetimes compare by instant, including fractional seconds, regardless of offset.
 * - Lists and objects compare structurally, with the same rules for their members.
 */
final class ValueComparator {

	private const DATETIME_PATTERN = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,9}))?(?:Z|([+-])([0-9]{2}):([0-9]{2}))\z/';

	/**
	 * Whether two present values are equal. Values of different types are not equal.
	 *
	 * @param DataValue $left  Left value; not missing.
	 * @param DataValue $right Right value; not missing.
	 */
	public static function equal( DataValue $left, DataValue $right ): bool {
		$type = $left->type();
		if ( $type !== $right->type() ) {
			return false;
		}

		if ( ValueType::DECIMAL === $type || ValueType::DATETIME === $type ) {
			return 0 === self::order( $left, $right );
		}

		if ( ValueType::LIST === $type ) {
			$mine   = $left->list_items();
			$theirs = $right->list_items();
			if ( count( $mine ) !== count( $theirs ) ) {
				return false;
			}
			foreach ( $mine as $index => $item ) {
				if ( ! self::equal( $item, $theirs[ $index ] ) ) {
					return false;
				}
			}

			return true;
		}

		if ( ValueType::OBJECT === $type ) {
			$mine   = $left->object_entries();
			$theirs = $right->object_entries();
			if ( count( $mine ) !== count( $theirs ) ) {
				return false;
			}
			foreach ( $mine as $index => $entry ) {
				if ( $entry[0] !== $theirs[ $index ][0] || ! self::equal( $entry[1], $theirs[ $index ][1] ) ) {
					return false;
				}
			}

			return true;
		}

		return $left->raw() === $right->raw();
	}

	/**
	 * Orders two present values of the same ordered type: integer, decimal or datetime.
	 *
	 * @param DataValue $left  Left value.
	 * @param DataValue $right Right value of the same type.
	 * @return int -1, 0 or 1.
	 * @throws InvalidArgumentException When the types differ or are not ordered.
	 */
	public static function order( DataValue $left, DataValue $right ): int {
		$type = $left->type();
		if ( $type !== $right->type() ) {
			throw new InvalidArgumentException( 'webhook_craft_operands_incompatible' );
		}

		$a = $left->raw();
		$b = $right->raw();

		if ( ValueType::INTEGER === $type && is_int( $a ) && is_int( $b ) ) {
			return $a <=> $b;
		}

		if ( ValueType::DECIMAL === $type && is_string( $a ) && is_string( $b ) ) {
			return DecimalMath::compare( $a, $b );
		}

		if ( ValueType::DATETIME === $type && is_string( $a ) && is_string( $b ) ) {
			$x = self::instant( $a );
			$y = self::instant( $b );

			return 0 !== ( $x[0] <=> $y[0] ) ? $x[0] <=> $y[0] : strcmp( $x[1], $y[1] ) <=> 0;
		}

		throw new InvalidArgumentException( 'webhook_craft_operand_type_mismatch' );
	}

	/**
	 * Whether a type can be ordered.
	 *
	 * @param ValueType $type Type.
	 */
	public static function is_ordered( ValueType $type ): bool {
		return ValueType::INTEGER === $type || ValueType::DECIMAL === $type || ValueType::DATETIME === $type;
	}

	/**
	 * An RFC3339 datetime as UTC epoch seconds and nine fractional digits.
	 *
	 * @param string $datetime Datetime validated by DataValue::datetime().
	 * @return array{0: int, 1: string}
	 * @throws InvalidArgumentException When the text is not a supported datetime.
	 */
	private static function instant( string $datetime ): array {
		if ( 1 !== preg_match( self::DATETIME_PATTERN, $datetime, $parts, PREG_UNMATCHED_AS_NULL ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_datetime' );
		}

		$days    = self::days_from_civil( intval( $parts[1] ), intval( $parts[2] ), intval( $parts[3] ) );
		$seconds = $days * 86400 + intval( $parts[4] ) * 3600 + intval( $parts[5] ) * 60 + intval( $parts[6] );

		if ( null !== $parts[8] ) {
			$offset   = intval( $parts[9] ) * 3600 + intval( $parts[10] ) * 60;
			$seconds -= '+' === $parts[8] ? $offset : -$offset;
		}

		return array( $seconds, str_pad( $parts[7] ?? '', 9, '0' ) );
	}

	/**
	 * Days since 1970-01-01 in the proleptic Gregorian calendar, for every year from 1 to
	 * 9999 (H. Hinnant's days_from_civil). Integer arithmetic only.
	 *
	 * @param int $year  Year.
	 * @param int $month Month, 1–12.
	 * @param int $day   Day, 1–31.
	 */
	private static function days_from_civil( int $year, int $month, int $day ): int {
		$year -= $month <= 2 ? 1 : 0;

		$era         = intdiv( $year >= 0 ? $year : $year - 399, 400 );
		$year_of_era = $year - $era * 400;
		$day_of_year = intdiv( 153 * ( $month + ( $month > 2 ? -3 : 9 ) ) + 2, 5 ) + $day - 1;
		$day_of_era  = $year_of_era * 365 + intdiv( $year_of_era, 4 ) - intdiv( $year_of_era, 100 ) + $day_of_year;

		return $era * 146097 + $day_of_era - 719468;
	}
}
