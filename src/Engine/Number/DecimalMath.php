<?php
/**
 * Exact decimal arithmetic on canonical strings.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Number;

use InvalidArgumentException;

/**
 * Exact comparison and rounding of canonical decimal and integer text (ADR-0009). Values never
 * pass through a PHP float, and no optional extension (bcmath, gmp) is used (ADR-0001).
 *
 * Accepted text: `-?(0|[1-9][0-9]*)(\.[0-9]+)?`, without negative zero. Results never contain
 * negative zero.
 */
final class DecimalMath {

	private const PATTERN = '/^(-?)(0|[1-9][0-9]*)(?:\.([0-9]+))?\z/';

	public const HALF_UP   = 'half_up';
	public const HALF_EVEN = 'half_even';
	public const DOWN      = 'down';
	public const UP        = 'up';

	public const MODES = array( self::HALF_UP, self::HALF_EVEN, self::DOWN, self::UP );

	/**
	 * Compares two numbers by value, regardless of scale (`"849.0"` equals `"849.00"`).
	 *
	 * @param string $left  Canonical decimal or integer text.
	 * @param string $right Canonical decimal or integer text.
	 * @return int -1, 0 or 1.
	 */
	public static function compare( string $left, string $right ): int {
		$a = self::parts( $left );
		$b = self::parts( $right );

		$a_zero = self::is_zero( $a );
		$b_zero = self::is_zero( $b );
		if ( $a_zero && $b_zero ) {
			return 0;
		}

		$a_sign = $a_zero ? 0 : ( $a['negative'] ? -1 : 1 );
		$b_sign = $b_zero ? 0 : ( $b['negative'] ? -1 : 1 );
		if ( $a_sign !== $b_sign ) {
			return $a_sign <=> $b_sign;
		}

		$magnitude = self::compare_magnitude( $a, $b );

		return $a['negative'] ? -$magnitude : $magnitude;
	}

	/**
	 * Rounds to exactly `$scale` fractional digits.
	 *
	 * Modes: `half_up` and `half_even` round to nearest (ties away from zero, or to the even
	 * digit); `down` truncates toward zero; `up` rounds away from zero.
	 *
	 * @param string $value Canonical decimal or integer text.
	 * @param int    $scale Fractional digits, 0–10.
	 * @param string $mode  One of MODES.
	 * @throws InvalidArgumentException When the scale or mode is invalid.
	 */
	public static function round( string $value, int $scale, string $mode ): string {
		if ( $scale < 0 || $scale > 10 || ! in_array( $mode, self::MODES, true ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_transform_options' );
		}

		$parts    = self::parts( $value );
		$fraction = $parts['fraction'];

		if ( strlen( $fraction ) <= $scale ) {
			return self::format( $parts['negative'], $parts['integer'], str_pad( $fraction, $scale, '0' ) );
		}

		$kept      = substr( $fraction, 0, $scale );
		$dropped   = substr( $fraction, $scale );
		$digits    = $parts['integer'] . $kept;
		$increment = false;

		if ( self::UP === $mode ) {
			$increment = '' !== trim( $dropped, '0' );
		} elseif ( self::HALF_UP === $mode || self::HALF_EVEN === $mode ) {
			$first = intval( $dropped[0] );
			$rest  = substr( $dropped, 1 );
			if ( $first > 5 || ( 5 === $first && '' !== trim( $rest, '0' ) ) ) {
				$increment = true;
			} elseif ( 5 === $first ) {
				// An exact tie.
				$increment = self::HALF_UP === $mode || 1 === intval( substr( $digits, -1 ) ) % 2;
			}
		}

		if ( $increment ) {
			$digits = self::add_one( $digits );
		}

		$integer = substr( $digits, 0, strlen( $digits ) - $scale );
		$integer = ltrim( $integer, '0' );

		return self::format( $parts['negative'], '' === $integer ? '0' : $integer, substr( $digits, strlen( $digits ) - $scale ) );
	}

	/**
	 * Most digits an arithmetic operand may have (integer and fraction digits together).
	 * Larger values are refused instead of slowing every evaluation down.
	 */
	public const MAX_OPERAND_DIGITS = 60;

	/**
	 * Exact sum. The result keeps the larger scale of the two (`"1.5" + "2.25"` is `"3.75"`).
	 *
	 * @param string $left  Canonical decimal or integer text.
	 * @param string $right Canonical decimal or integer text.
	 * @throws InvalidArgumentException When an operand is not canonical or too long.
	 */
	public static function add( string $left, string $right ): string {
		$a     = self::scaled( $left );
		$b     = self::scaled( $right );
		$scale = max( $a['scale'], $b['scale'] );
		$x     = $a['digits'] . str_repeat( '0', $scale - $a['scale'] );
		$y     = $b['digits'] . str_repeat( '0', $scale - $b['scale'] );

		if ( $a['negative'] === $b['negative'] ) {
			return self::from_scaled( $a['negative'], self::big_add( $x, $y ), $scale );
		}

		$order = self::big_compare( $x, $y );
		if ( 0 === $order ) {
			return self::from_scaled( false, '0', $scale );
		}

		return $order > 0
			? self::from_scaled( $a['negative'], self::big_subtract( $x, $y ), $scale )
			: self::from_scaled( $b['negative'], self::big_subtract( $y, $x ), $scale );
	}

	/**
	 * Exact product. The result's scale is the sum of the operands' scales.
	 *
	 * @param string $left  Canonical decimal or integer text.
	 * @param string $right Canonical decimal or integer text.
	 * @throws InvalidArgumentException When an operand is not canonical or too long.
	 */
	public static function multiply( string $left, string $right ): string {
		$a = self::scaled( $left );
		$b = self::scaled( $right );

		return self::from_scaled( $a['negative'] !== $b['negative'], self::big_multiply( $a['digits'], $b['digits'] ), $a['scale'] + $b['scale'] );
	}

	/**
	 * Quotient rounded to exactly `$scale` fractional digits with `$mode` (see round()).
	 *
	 * @param string $dividend Canonical decimal or integer text.
	 * @param string $divisor  Canonical decimal or integer text, not zero.
	 * @param int    $scale    Fractional digits, 0–10.
	 * @param string $mode     One of MODES.
	 * @throws InvalidArgumentException When the divisor is zero, or an argument is invalid.
	 */
	public static function divide( string $dividend, string $divisor, int $scale, string $mode ): string {
		if ( $scale < 0 || $scale > 10 || ! in_array( $mode, self::MODES, true ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_transform_options' );
		}

		$a = self::scaled( $dividend );
		$b = self::scaled( $divisor );
		if ( '0' === $b['digits'] ) {
			throw new InvalidArgumentException( 'webhook_craft_division_by_zero' );
		}

		// a / b = (A / 10^sa) / (B / 10^sb), so the quotient in units of 10^-scale is
		// (A * 10^(sb + scale)) / (B * 10^sa).
		$numerator   = self::big_normalize( $a['digits'] . str_repeat( '0', $b['scale'] + $scale ) );
		$denominator = self::big_normalize( $b['digits'] . str_repeat( '0', $a['scale'] ) );

		[ $quotient, $remainder ] = self::big_divide( $numerator, $denominator );

		$increment = false;
		if ( '0' !== $remainder ) {
			if ( self::UP === $mode ) {
				$increment = true;
			} elseif ( self::HALF_UP === $mode || self::HALF_EVEN === $mode ) {
				$half      = self::big_compare( self::big_add( $remainder, $remainder ), $denominator );
				$increment = $half > 0 || ( 0 === $half && ( self::HALF_UP === $mode || 1 === intval( substr( $quotient, -1 ) ) % 2 ) );
			}
		}

		if ( $increment ) {
			$quotient = self::add_one( $quotient );
		}

		return self::from_scaled( $a['negative'] !== $b['negative'], $quotient, $scale );
	}

	/**
	 * Number of integer and fraction digits of canonical text.
	 *
	 * @param string $value Canonical decimal or integer text.
	 * @throws InvalidArgumentException When the text is not canonical.
	 */
	public static function digit_count( string $value ): int {
		$parts = self::parts( $value );

		return strlen( $parts['integer'] ) + strlen( $parts['fraction'] );
	}

	/**
	 * Number of fraction digits of canonical text.
	 *
	 * @param string $value Canonical decimal or integer text.
	 * @throws InvalidArgumentException When the text is not canonical.
	 */
	public static function scale_of( string $value ): int {
		return strlen( self::parts( $value )['fraction'] );
	}

	/**
	 * Canonical text as a whole number of its smallest unit.
	 *
	 * @param string $value Canonical decimal or integer text.
	 * @return array{negative: bool, digits: string, scale: int}
	 * @throws InvalidArgumentException When the text is not canonical or too long.
	 */
	private static function scaled( string $value ): array {
		$parts = self::parts( $value );
		if ( strlen( $parts['integer'] ) + strlen( $parts['fraction'] ) > self::MAX_OPERAND_DIGITS ) {
			throw new InvalidArgumentException( 'webhook_craft_number_overflow' );
		}

		return array(
			'negative' => $parts['negative'],
			'digits'   => self::big_normalize( $parts['integer'] . $parts['fraction'] ),
			'scale'    => strlen( $parts['fraction'] ),
		);
	}

	/**
	 * Canonical text of a whole number of 10^-scale units.
	 *
	 * @param bool   $negative Sign.
	 * @param string $digits   Non-negative digits.
	 * @param int    $scale    Fraction digits.
	 */
	private static function from_scaled( bool $negative, string $digits, int $scale ): string {
		$digits  = str_pad( self::big_normalize( $digits ), $scale + 1, '0', STR_PAD_LEFT );
		$integer = ltrim( substr( $digits, 0, strlen( $digits ) - $scale ), '0' );

		return self::format( $negative, '' === $integer ? '0' : $integer, substr( $digits, strlen( $digits ) - $scale ) );
	}

	/**
	 * Digits without leading zeros ("0" for zero).
	 *
	 * @param string $digits Digits.
	 */
	private static function big_normalize( string $digits ): string {
		$trimmed = ltrim( $digits, '0' );

		return '' === $trimmed ? '0' : $trimmed;
	}

	/**
	 * Compares two normalized non-negative integers.
	 *
	 * @param string $a Digits.
	 * @param string $b Digits.
	 */
	private static function big_compare( string $a, string $b ): int {
		$a = self::big_normalize( $a );
		$b = self::big_normalize( $b );

		return 0 !== ( strlen( $a ) <=> strlen( $b ) ) ? strlen( $a ) <=> strlen( $b ) : strcmp( $a, $b ) <=> 0;
	}

	/**
	 * Sum of two non-negative integers.
	 *
	 * @param string $a Digits.
	 * @param string $b Digits.
	 */
	private static function big_add( string $a, string $b ): string {
		$width  = max( strlen( $a ), strlen( $b ) );
		$a      = str_pad( $a, $width, '0', STR_PAD_LEFT );
		$b      = str_pad( $b, $width, '0', STR_PAD_LEFT );
		$result = '';
		$carry  = 0;
		for ( $i = $width - 1; $i >= 0; --$i ) {
			$sum    = intval( $a[ $i ] ) + intval( $b[ $i ] ) + $carry;
			$result = (string) ( $sum % 10 ) . $result;
			$carry  = intdiv( $sum, 10 );
		}

		return self::big_normalize( ( $carry > 0 ? (string) $carry : '' ) . $result );
	}

	/**
	 * Difference of two non-negative integers, the first not smaller.
	 *
	 * @param string $a Digits.
	 * @param string $b Digits.
	 */
	private static function big_subtract( string $a, string $b ): string {
		$width  = max( strlen( $a ), strlen( $b ) );
		$a      = str_pad( $a, $width, '0', STR_PAD_LEFT );
		$b      = str_pad( $b, $width, '0', STR_PAD_LEFT );
		$result = '';
		$borrow = 0;
		for ( $i = $width - 1; $i >= 0; --$i ) {
			$difference = intval( $a[ $i ] ) - intval( $b[ $i ] ) - $borrow;
			$borrow     = $difference < 0 ? 1 : 0;
			$result     = (string) ( $difference + 10 * $borrow ) . $result;
		}

		return self::big_normalize( $result );
	}

	/**
	 * Product of two non-negative integers.
	 *
	 * @param string $a Digits.
	 * @param string $b Digits.
	 */
	private static function big_multiply( string $a, string $b ): string {
		$columns = array_fill( 0, strlen( $a ) + strlen( $b ), 0 );
		for ( $i = strlen( $a ) - 1; $i >= 0; --$i ) {
			for ( $j = strlen( $b ) - 1; $j >= 0; --$j ) {
				$columns[ $i + $j + 1 ] += intval( $a[ $i ] ) * intval( $b[ $j ] );
			}
		}

		for ( $k = count( $columns ) - 1; $k > 0; --$k ) {
			$columns[ $k - 1 ] += intdiv( $columns[ $k ], 10 );
			$columns[ $k ]      = $columns[ $k ] % 10;
		}

		return self::big_normalize( implode( '', $columns ) );
	}

	/**
	 * Quotient and remainder of two non-negative integers, the divisor not zero.
	 *
	 * @param string $a Dividend digits.
	 * @param string $b Divisor digits.
	 * @return array{0: string, 1: string}
	 */
	private static function big_divide( string $a, string $b ): array {
		$quotient  = '';
		$remainder = '0';
		$length    = strlen( $a );
		for ( $i = 0; $i < $length; ++$i ) {
			$remainder = self::big_normalize( $remainder . $a[ $i ] );
			$digit     = 0;
			while ( self::big_compare( $remainder, $b ) >= 0 ) {
				$remainder = self::big_subtract( $remainder, $b );
				++$digit;
			}
			$quotient .= (string) $digit;
		}

		return array( self::big_normalize( $quotient ), $remainder );
	}

	/**
	 * Whether the text is a canonical decimal or integer.
	 *
	 * @param string $value Text.
	 */
	public static function is_canonical( string $value ): bool {
		return 1 === preg_match( self::PATTERN, $value ) && 1 !== preg_match( '/^-0(\.0+)?\z/', $value );
	}

	/**
	 * Splits canonical text.
	 *
	 * @param string $value Text.
	 * @return array{negative: bool, integer: string, fraction: string}
	 * @throws InvalidArgumentException When the text is not canonical.
	 */
	private static function parts( string $value ): array {
		if ( ! self::is_canonical( $value ) || 1 !== preg_match( self::PATTERN, $value, $match ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_decimal' );
		}

		return array(
			'negative' => '-' === $match[1],
			'integer'  => $match[2],
			'fraction' => $match[3] ?? '',
		);
	}

	/**
	 * Whether the parts are zero.
	 *
	 * @param array{negative: bool, integer: string, fraction: string} $parts Parts.
	 */
	private static function is_zero( array $parts ): bool {
		return '0' === $parts['integer'] && '' === trim( $parts['fraction'], '0' );
	}

	/**
	 * Compares absolute values.
	 *
	 * @param array{negative: bool, integer: string, fraction: string} $a Left.
	 * @param array{negative: bool, integer: string, fraction: string} $b Right.
	 */
	private static function compare_magnitude( array $a, array $b ): int {
		$by_length = strlen( $a['integer'] ) <=> strlen( $b['integer'] );
		if ( 0 !== $by_length ) {
			return $by_length;
		}

		$by_integer = strcmp( $a['integer'], $b['integer'] ) <=> 0;
		if ( 0 !== $by_integer ) {
			return $by_integer;
		}

		$width = max( strlen( $a['fraction'] ), strlen( $b['fraction'] ) );

		return strcmp( str_pad( $a['fraction'], $width, '0' ), str_pad( $b['fraction'], $width, '0' ) ) <=> 0;
	}

	/**
	 * Adds one to a string of decimal digits.
	 *
	 * @param string $digits Digits.
	 */
	private static function add_one( string $digits ): string {
		$position = strlen( $digits ) - 1;
		while ( $position >= 0 && '9' === $digits[ $position ] ) {
			$digits[ $position ] = '0';
			--$position;
		}

		if ( $position < 0 ) {
			return '1' . $digits;
		}

		$digits[ $position ] = (string) ( intval( $digits[ $position ] ) + 1 );

		return $digits;
	}

	/**
	 * Formats a result, never as negative zero.
	 *
	 * @param bool   $negative Sign.
	 * @param string $integer  Integer digits.
	 * @param string $fraction Fraction digits.
	 */
	private static function format( bool $negative, string $integer, string $fraction ): string {
		$zero = '0' === $integer && '' === trim( $fraction, '0' );
		$text = $integer . ( '' === $fraction ? '' : '.' . $fraction );

		return $negative && ! $zero ? '-' . $text : $text;
	}
}
