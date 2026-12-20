<?php
/**
 * Presentation formatting of exact numbers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Number;

use InvalidArgumentException;

/**
 * Formats canonical decimal text for people, with explicit separators and grouping, and no
 * locale data (ADR-0024). Rounding is exact (DecimalMath). The result is text, never a number.
 */
final class NumberText {

	public const GROUPING_STANDARD = 'standard';
	public const GROUPING_INDIAN   = 'indian';
	public const GROUPINGS         = array( self::GROUPING_STANDARD, self::GROUPING_INDIAN );

	/**
	 * Formats a number.
	 *
	 * `standard` grouping separates every three digits (1,234,567); `indian` separates the
	 * last three and then every two (12,34,567). An empty thousands separator turns grouping
	 * off. Negative values start with "-".
	 *
	 * @param string $value               Canonical decimal or integer text.
	 * @param int    $decimals            Fraction digits, 0–10.
	 * @param string $mode                Rounding mode (DecimalMath::MODES).
	 * @param string $decimal_separator   Decimal separator.
	 * @param string $thousands_separator Thousands separator, possibly empty.
	 * @param string $grouping            One of GROUPINGS.
	 * @return array{negative: bool, text: string} The sign, and the digits without it.
	 * @throws InvalidArgumentException When an argument is invalid.
	 */
	public static function format( string $value, int $decimals, string $mode, string $decimal_separator, string $thousands_separator, string $grouping ): array {
		if ( ! in_array( $grouping, self::GROUPINGS, true ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_transform_options' );
		}

		$rounded  = DecimalMath::round( $value, $decimals, $mode );
		$negative = str_starts_with( $rounded, '-' );
		$parts    = explode( '.', ltrim( $rounded, '-' ), 2 );
		$integer  = self::group( $parts[0], $thousands_separator, $grouping );

		return array(
			'negative' => $negative,
			'text'     => isset( $parts[1] ) ? $integer . $decimal_separator . $parts[1] : $integer,
		);
	}

	/**
	 * Groups integer digits.
	 *
	 * @param string $digits    Digits.
	 * @param string $separator Separator.
	 * @param string $grouping  Grouping.
	 */
	private static function group( string $digits, string $separator, string $grouping ): string {
		if ( '' === $separator || strlen( $digits ) <= 3 ) {
			return $digits;
		}

		$groups = array( substr( $digits, -3 ) );
		$rest   = substr( $digits, 0, -3 );
		$size   = self::GROUPING_INDIAN === $grouping ? 2 : 3;
		$length = strlen( $rest );
		for ( ; $length > $size; $length -= $size ) {
			array_unshift( $groups, substr( $rest, $length - $size, $size ) );
		}
		array_unshift( $groups, substr( $rest, 0, $length ) );

		return implode( $separator, $groups );
	}
}
