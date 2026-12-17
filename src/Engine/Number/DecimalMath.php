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
