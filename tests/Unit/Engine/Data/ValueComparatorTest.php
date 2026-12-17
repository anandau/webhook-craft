<?php
/**
 * Value comparator tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Data;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Data\ValueComparator;

/**
 * Covers type-strict equality, exact decimals and datetime instants.
 */
final class ValueComparatorTest extends TestCase {

	public function test_values_of_different_types_are_never_equal(): void {
		$pairs = array(
			array( DataValue::integer( 0 ), DataValue::boolean( false ) ),
			array( DataValue::string( '' ), DataValue::null() ),
			array( DataValue::integer( 849 ), DataValue::decimal( '849.00' ) ),
			array( DataValue::string( '1' ), DataValue::integer( 1 ) ),
			array( DataValue::list_of( array() ), DataValue::object_of( array() ) ),
		);

		foreach ( $pairs as $pair ) {
			self::assertFalse( ValueComparator::equal( $pair[0], $pair[1] ) );
			self::assertFalse( ValueComparator::equal( $pair[1], $pair[0] ) );
		}
	}

	public function test_scalars_compare_exactly(): void {
		self::assertTrue( ValueComparator::equal( DataValue::decimal( '849.0' ), DataValue::decimal( '849.00' ) ) );
		self::assertFalse( ValueComparator::equal( DataValue::decimal( '849.01' ), DataValue::decimal( '849.00' ) ) );
		self::assertTrue( ValueComparator::equal( DataValue::null(), DataValue::null() ) );
		self::assertFalse( ValueComparator::equal( DataValue::string( 'Cod' ), DataValue::string( 'cod' ) ), 'Case-sensitive.' );
		self::assertTrue( ValueComparator::equal( DataValue::boolean( false ), DataValue::boolean( false ) ) );
	}

	public function test_datetimes_compare_by_instant(): void {
		$utc     = DataValue::datetime( '2026-12-16T06:00:00Z' );
		$kolkata = DataValue::datetime( '2026-12-16T11:30:00+05:30' );
		$later   = DataValue::datetime( '2026-12-16T06:00:00.000000001Z' );
		$west    = DataValue::datetime( '2026-12-16T01:00:00-05:00' );

		self::assertTrue( ValueComparator::equal( $utc, $kolkata ) );
		self::assertTrue( ValueComparator::equal( $utc, $west ) );
		self::assertSame( -1, ValueComparator::order( $utc, $later ), 'Nanoseconds count.' );
		self::assertSame( 0, ValueComparator::order( DataValue::datetime( '2026-12-16T06:00:00.5Z' ), DataValue::datetime( '2026-12-16T06:00:00.500Z' ) ) );
		self::assertSame( 1, ValueComparator::order( DataValue::datetime( '2027-01-01T00:00:00+14:00' ), DataValue::datetime( '2026-12-31T00:00:00Z' ) ) );
		self::assertSame( -1, ValueComparator::order( DataValue::datetime( '0001-01-01T00:00:00Z' ), DataValue::datetime( '0099-03-01T00:00:00Z' ) ), 'Early years are not remapped.' );
		self::assertSame( 0, ValueComparator::order( DataValue::datetime( '2024-02-29T23:59:59-00:01' ), DataValue::datetime( '2024-03-01T00:00:59Z' ) ), 'Leap day and offset carry.' );
	}

	public function test_orders_integers_and_decimals(): void {
		self::assertSame( -1, ValueComparator::order( DataValue::integer( PHP_INT_MIN ), DataValue::integer( PHP_INT_MAX ) ) );
		self::assertSame( 1, ValueComparator::order( DataValue::decimal( '0.1' ), DataValue::decimal( '0.09' ) ) );
	}

	public function test_ordering_needs_one_ordered_type(): void {
		$cases = array(
			array( DataValue::integer( 1 ), DataValue::decimal( '1' ), 'webhook_craft_operands_incompatible' ),
			array( DataValue::string( 'a' ), DataValue::string( 'b' ), 'webhook_craft_operand_type_mismatch' ),
			array( DataValue::boolean( true ), DataValue::boolean( false ), 'webhook_craft_operand_type_mismatch' ),
		);

		foreach ( $cases as $case ) {
			try {
				ValueComparator::order( $case[0], $case[1] );
				self::fail( 'Ordered ' . $case[2] );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( $case[2], $e->getMessage() );
			}
		}
	}

	public function test_containers_compare_structurally(): void {
		$a = DataValue::list_of( array( DataValue::decimal( '1.0' ), DataValue::object_of( array( 'k' => DataValue::string( 'v' ) ) ) ) );
		$b = DataValue::list_of( array( DataValue::decimal( '1.00' ), DataValue::object_of( array( 'k' => DataValue::string( 'v' ) ) ) ) );

		self::assertTrue( ValueComparator::equal( $a, $b ) );
		self::assertFalse( ValueComparator::equal( $a, DataValue::list_of( array( DataValue::decimal( '1.0' ) ) ) ) );
	}
}
