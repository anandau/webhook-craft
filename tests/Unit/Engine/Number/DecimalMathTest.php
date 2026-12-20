<?php
/**
 * Decimal math tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Number;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * Covers exact comparison and every rounding mode, without floats.
 */
final class DecimalMathTest extends TestCase {

	/**
	 * Comparison cases.
	 *
	 * @return iterable<string, array{0: string, 1: string, 2: int}>
	 */
	public static function comparisons(): iterable {
		yield 'equal scale-insensitive' => array( '849.0', '849.00', 0 );
		yield 'integer and decimal text' => array( '849', '849.000', 0 );
		yield 'zero forms' => array( '0', '0.000', 0 );
		yield 'fraction' => array( '0.1', '0.09', 1 );
		yield 'length' => array( '99.99', '100', -1 );
		yield 'negative' => array( '-1.5', '-1.25', -1 );
		yield 'sign' => array( '-0.01', '0', -1 );
		yield 'beyond float precision' => array( '9007199254740993.000000001', '9007199254740993', 1 );
		yield 'long fractions' => array( '0.30000000000000000001', '0.3', 1 );
	}

	/**
	 * Compares by value.
	 *
	 * @param string $left     Left.
	 * @param string $right    Right.
	 * @param int    $expected Expected order.
	 */
	#[DataProvider( 'comparisons' )]
	public function test_compares_exactly( string $left, string $right, int $expected ): void {
		self::assertSame( $expected, DecimalMath::compare( $left, $right ) );
		self::assertSame( -$expected, DecimalMath::compare( $right, $left ) );
	}

	/**
	 * Rounding cases.
	 *
	 * @return iterable<string, array{0: string, 1: int, 2: string, 3: string}>
	 */
	public static function roundings(): iterable {
		yield 'architecture example' => array( '849.005', 2, 'half_up', '849.01' );
		yield 'pads scale' => array( '849', 2, 'half_up', '849.00' );
		yield 'keeps exact scale' => array( '849.50', 2, 'down', '849.50' );
		yield 'scale zero' => array( '849.5', 0, 'half_up', '850' );
		yield 'half_up negative away from zero' => array( '-2.5', 0, 'half_up', '-3' );
		yield 'half_even down to even' => array( '2.5', 0, 'half_even', '2' );
		yield 'half_even up to even' => array( '3.5', 0, 'half_even', '4' );
		yield 'half_even not a tie' => array( '2.5000001', 0, 'half_even', '3' );
		yield 'half_even fraction digit' => array( '0.125', 2, 'half_even', '0.12' );
		yield 'down truncates' => array( '1.999', 2, 'down', '1.99' );
		yield 'down negative toward zero' => array( '-1.999', 2, 'down', '-1.99' );
		yield 'up away from zero' => array( '1.001', 2, 'up', '1.01' );
		yield 'up exact stays' => array( '1.0100', 2, 'up', '1.01' );
		yield 'up negative away from zero' => array( '-1.001', 2, 'up', '-1.01' );
		yield 'carry across integer' => array( '999.995', 2, 'half_up', '1000.00' );
		yield 'no negative zero' => array( '-0.001', 2, 'half_up', '0.00' );
		yield 'no negative zero truncated' => array( '-0.4', 0, 'down', '0' );
		yield 'large magnitude' => array( '123456789012345678901234567890.555', 2, 'half_up', '123456789012345678901234567890.56' );
		yield 'scale ten' => array( '0.123456789012', 10, 'half_up', '0.1234567890' );
	}

	/**
	 * Rounds exactly.
	 *
	 * @param string $value    Value.
	 * @param int    $scale    Scale.
	 * @param string $mode     Mode.
	 * @param string $expected Expected.
	 */
	#[DataProvider( 'roundings' )]
	public function test_rounds_exactly( string $value, int $scale, string $mode, string $expected ): void {
		self::assertSame( $expected, DecimalMath::round( $value, $scale, $mode ) );
	}

	public function test_rejects_non_canonical_text(): void {
		foreach ( array( '', '01', '1.', '.5', '+1', '1e3', '-0', '-0.00', ' 1', '1,5' ) as $text ) {
			self::assertFalse( DecimalMath::is_canonical( $text ), $text );

			try {
				DecimalMath::compare( $text, '1' );
				self::fail( 'Accepted ' . $text );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_invalid_decimal', $e->getMessage() );
			}
		}
	}

	public function test_rejects_invalid_rounding_options(): void {
		foreach ( array( array( -1, 'half_up' ), array( 11, 'half_up' ), array( 2, 'ceil' ) ) as $case ) {
			try {
				DecimalMath::round( '1.5', $case[0], $case[1] );
				self::fail( 'Accepted options.' );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_invalid_transform_options', $e->getMessage() );
			}
		}
	}

	public function test_add_is_exact_and_keeps_the_larger_scale(): void {
		self::assertSame( '3.75', DecimalMath::add( '1.5', '2.25' ) );
		self::assertSame( '849.00', DecimalMath::add( '598.00', '251.00' ) );
		self::assertSame( '-0.5', DecimalMath::add( '1', '-1.5' ) );
		self::assertSame( '0.0', DecimalMath::add( '-1.5', '1.5' ), 'Zero is never negative.' );
		self::assertSame( '10000000000000000000', DecimalMath::add( '9999999999999999999', '1' ), 'Beyond the integer range.' );
		self::assertSame( '-3', DecimalMath::add( '-1', '-2' ) );
	}

	public function test_multiply_is_exact(): void {
		self::assertSame( '152.8200', DecimalMath::multiply( '849.00', '0.18' ) );
		self::assertSame( '0.03', DecimalMath::multiply( '0.1', '0.3' ) );
		self::assertSame( '-6', DecimalMath::multiply( '-2', '3' ) );
		self::assertSame( '0.00', DecimalMath::multiply( '-0.1', '0.0' ), 'Zero is never negative.' );
		self::assertSame( '99999999999999999998900000000000000000001', DecimalMath::multiply( '99999999999999999999', '999999999999999999999' ) );
	}

	public function test_divide_rounds_the_exact_quotient(): void {
		self::assertSame( '3.33', DecimalMath::divide( '10', '3', 2, DecimalMath::HALF_UP ) );
		self::assertSame( '3.34', DecimalMath::divide( '10', '3', 2, DecimalMath::UP ) );
		self::assertSame( '0.12', DecimalMath::divide( '0.125', '1', 2, DecimalMath::HALF_EVEN ) );
		self::assertSame( '0.14', DecimalMath::divide( '0.135', '1', 2, DecimalMath::HALF_EVEN ) );
		self::assertSame( '0.13', DecimalMath::divide( '0.125', '1', 2, DecimalMath::HALF_UP ) );
		self::assertSame( '-0.67', DecimalMath::divide( '2', '-3', 2, DecimalMath::HALF_UP ), 'Ties and rounding are by magnitude.' );
		self::assertSame( '84900', DecimalMath::divide( '849.00', '0.01', 0, DecimalMath::DOWN ) );
		self::assertSame( '0.00', DecimalMath::divide( '-1', '1000', 2, DecimalMath::HALF_UP ), 'Zero is never negative.' );
	}

	public function test_arithmetic_refuses_bad_operands(): void {
		foreach ( array(
			static fn () => DecimalMath::divide( '1', '0.000', 2, DecimalMath::HALF_UP ),
			static fn () => DecimalMath::divide( '1', '3', 11, DecimalMath::HALF_UP ),
			static fn () => DecimalMath::add( '1.', '1' ),
			static fn () => DecimalMath::multiply( str_repeat( '9', 61 ), '1' ),
		) as $index => $call ) {
			try {
				$call();
				self::fail( 'Case ' . $index . ' did not fail.' );
			} catch ( InvalidArgumentException $e ) {
				self::assertMatchesRegularExpression( '/^webhook_craft_[a-z_]+\z/', $e->getMessage() );
			}
		}
	}
}
