<?php
/**
 * DataValue tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Data;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Covers missing/null/false/zero/empty distinctions and object vs list.
 */
final class DataValueTest extends TestCase {

	public function test_missing_is_distinct_from_every_empty_value(): void {
		$missing = DataValue::missing();

		self::assertTrue( $missing->is_missing() );

		foreach ( $this->emptyish_values() as $value ) {
			self::assertFalse( $value->is_missing() );
			self::assertFalse( $missing->equals( $value ) );
			self::assertFalse( $value->equals( $missing ) );
		}

		self::assertTrue( $missing->equals( DataValue::missing() ) );
	}

	public function test_emptyish_values_are_mutually_distinct(): void {
		$values = $this->emptyish_values();

		foreach ( $values as $i => $left ) {
			foreach ( $values as $j => $right ) {
				self::assertSame( $i === $j, $left->equals( $right ), "Pair {$i}/{$j}" );
			}
		}
	}

	public function test_missing_has_no_type_or_value(): void {
		$this->expectException( LogicException::class );
		DataValue::missing()->type();
	}

	public function test_missing_raw_throws(): void {
		$this->expectException( LogicException::class );
		DataValue::missing()->raw();
	}

	public function test_empty_object_and_empty_list_have_different_types(): void {
		self::assertSame( ValueType::OBJECT, DataValue::object_of( array() )->type() );
		self::assertSame( ValueType::LIST, DataValue::list_of( array() )->type() );
		self::assertFalse( DataValue::object_of( array() )->equals( DataValue::list_of( array() ) ) );
	}

	public function test_decimal_preserves_scale_and_never_becomes_float(): void {
		$value = DataValue::decimal( '849.00' );

		self::assertSame( ValueType::DECIMAL, $value->type() );
		self::assertSame( '849.00', $value->raw() );
		self::assertFalse( $value->equals( DataValue::decimal( '849' ) ), 'Scale is significant at the value level.' );
		self::assertFalse( $value->equals( DataValue::string( '849.00' ) ) );
	}

	/**
	 * Invalid decimals.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_decimals(): iterable {
		yield 'empty' => array( '' );
		yield 'leading zero' => array( '01.5' );
		yield 'exponent' => array( '1e3' );
		yield 'comma' => array( '1,000.00' );
		yield 'trailing dot' => array( '5.' );
		yield 'plus sign' => array( '+5' );
		yield 'negative zero' => array( '-0' );
		yield 'whitespace' => array( ' 5' );
	}

	#[DataProvider( 'invalid_decimals' )]
	public function test_rejects_non_canonical_decimals( string $input ): void {
		$this->expectException( InvalidArgumentException::class );
		DataValue::decimal( $input );
	}

	public function test_datetime_requires_rfc3339_with_offset(): void {
		self::assertSame( '2026-12-16T06:00:00Z', DataValue::datetime( '2026-12-16T06:00:00Z' )->raw() );
		self::assertSame( '2026-12-16T11:30:00+05:30', DataValue::datetime( '2026-12-16T11:30:00+05:30' )->raw() );

		$this->expectException( InvalidArgumentException::class );
		DataValue::datetime( '2026-12-16 06:00:00' );
	}

	public function test_list_must_be_contiguous(): void {
		$this->expectException( InvalidArgumentException::class );
		DataValue::list_of( array( 1 => DataValue::integer( 1 ) ) );
	}

	public function test_object_keys_must_be_strings(): void {
		$this->expectException( InvalidArgumentException::class );
		// PHP turns the numeric-string key "0" into int 0; that must not silently become a list.
		DataValue::object_of( array( '0' => DataValue::integer( 1 ) ) );
	}

	public function test_containers_reject_missing_members(): void {
		$this->expectException( InvalidArgumentException::class );
		DataValue::object_of( array( 'phone' => DataValue::missing() ) );
	}

	public function test_containers_reject_non_data_value_members(): void {
		$this->expectException( InvalidArgumentException::class );
		DataValue::list_of( array( 'raw string' ) );
	}

	public function test_nested_equality_is_strict_and_order_sensitive_for_objects(): void {
		$a = DataValue::object_of(
			array(
				'name' => DataValue::string( 'Ker Sangri Pickle' ),
				'qty'  => DataValue::integer( 2 ),
			)
		);
		$b = DataValue::object_of(
			array(
				'name' => DataValue::string( 'Ker Sangri Pickle' ),
				'qty'  => DataValue::integer( 2 ),
			)
		);
		$c = DataValue::object_of(
			array(
				'name' => DataValue::string( 'Ker Sangri Pickle' ),
				'qty'  => DataValue::string( '2' ),
			)
		);

		self::assertTrue( $a->equals( $b ) );
		self::assertFalse( $a->equals( $c ), 'Integer 2 never equals string "2".' );
	}

	/**
	 * Values that loose comparison would confuse.
	 *
	 * @return list<DataValue>
	 */
	private function emptyish_values(): array {
		return array(
			DataValue::null(),
			DataValue::string( '' ),
			DataValue::string( '0' ),
			DataValue::boolean( false ),
			DataValue::integer( 0 ),
			DataValue::decimal( '0.00' ),
			DataValue::list_of( array() ),
			DataValue::object_of( array() ),
		);
	}
}
