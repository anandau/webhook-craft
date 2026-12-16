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

	public function test_rejects_negative_zero_decimals_at_any_scale(): void {
		foreach ( array( '-0', '-0.0', '-0.00', '-00.00' ) as $input ) {
			try {
				DataValue::decimal( $input );
				self::fail( "Accepted {$input}" );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_invalid_decimal', $e->getMessage() );
			}
		}

		self::assertSame( '0.00', DataValue::decimal( '0.00' )->raw() );
		self::assertSame( '-0.01', DataValue::decimal( '-0.01' )->raw() );
	}

	/**
	 * Valid RFC3339 datetimes, kept exactly as given.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function valid_datetimes(): iterable {
		yield 'utc' => array( '2026-12-16T06:00:00Z' );
		yield 'positive offset' => array( '2026-12-16T11:30:00+05:30' );
		yield 'negative offset' => array( '2026-12-16T01:00:00-05:00' );
		yield 'leap day, divisible by 4' => array( '2024-02-29T00:00:00Z' );
		yield 'leap day, divisible by 400' => array( '2000-02-29T12:00:00Z' );
		yield 'one fractional digit' => array( '2026-12-16T06:00:00.5Z' );
		yield 'nine fractional digits' => array( '2026-12-16T06:00:00.123456789+05:45' );
		yield 'end of day' => array( '2026-12-31T23:59:59Z' );
		yield 'extreme offsets' => array( '2026-01-01T00:00:00+23:59' );
		yield 'earliest year' => array( '0001-01-01T00:00:00Z' );
		yield 'positive zero offset' => array( '2026-12-16T06:00:00+00:00' );
	}

	#[DataProvider( 'valid_datetimes' )]
	public function test_accepts_valid_rfc3339_datetimes_without_normalizing( string $input ): void {
		$value = DataValue::datetime( $input );

		self::assertSame( ValueType::DATETIME, $value->type() );
		self::assertSame( $input, $value->raw() );
	}

	/**
	 * Invalid or unsupported datetimes.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_datetimes(): iterable {
		yield 'February 30' => array( '2026-02-30T10:00:00Z' );
		yield 'out-of-range everything' => array( '2026-99-99T25:70:00Z' );
		yield 'month 13' => array( '2026-13-01T00:00:00Z' );
		yield 'month 00' => array( '2026-00-10T00:00:00Z' );
		yield 'day 00' => array( '2026-01-00T00:00:00Z' );
		yield 'April 31' => array( '2026-04-31T00:00:00Z' );
		yield 'leap day in a common year' => array( '2026-02-29T00:00:00Z' );
		yield 'leap day in a century year' => array( '1900-02-29T00:00:00Z' );
		yield 'hour 24' => array( '2026-12-16T24:00:00Z' );
		yield 'minute 60' => array( '2026-12-16T10:60:00Z' );
		yield 'leap second (unsupported)' => array( '2026-12-31T23:59:60Z' );
		yield 'offset hour 24' => array( '2026-12-16T10:00:00+24:00' );
		yield 'offset minute 60' => array( '2026-12-16T10:00:00+05:60' );
		yield 'unknown local offset (unsupported)' => array( '2026-12-16T10:00:00-00:00' );
		yield 'year 0000 (unsupported)' => array( '0000-01-01T00:00:00Z' );
		yield 'no offset' => array( '2026-12-16T06:00:00' );
		yield 'space separator' => array( '2026-12-16 06:00:00Z' );
		yield 'lowercase separators (unsupported)' => array( '2026-12-16t06:00:00z' );
		yield 'ten fractional digits' => array( '2026-12-16T06:00:00.1234567890Z' );
		yield 'empty fraction' => array( '2026-12-16T06:00:00.Z' );
		yield 'compact offset' => array( '2026-12-16T06:00:00+0530' );
		yield 'trailing newline' => array( "2026-12-16T06:00:00Z\n" );
		yield 'non-ASCII digits' => array( '２026-12-16T06:00:00Z' );
	}

	#[DataProvider( 'invalid_datetimes' )]
	public function test_rejects_invalid_or_unsupported_datetimes( string $input ): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_invalid_datetime' ) );
		DataValue::datetime( $input );
	}

	public function test_integer_covers_the_full_php_range(): void {
		self::assertSame( PHP_INT_MAX, DataValue::integer( PHP_INT_MAX )->raw() );
		self::assertSame( PHP_INT_MIN, DataValue::integer( PHP_INT_MIN )->raw() );
		self::assertFalse( DataValue::integer( 1 )->equals( DataValue::decimal( '1' ) ), 'Integer 1 is not decimal 1.' );
	}

	public function test_integer_from_string_is_exact_at_the_boundaries(): void {
		self::assertSame( PHP_INT_MAX, DataValue::integer_from_string( (string) PHP_INT_MAX )->raw() );
		self::assertSame( PHP_INT_MIN, DataValue::integer_from_string( (string) PHP_INT_MIN )->raw() );
		self::assertSame( 9007199254740993, DataValue::integer_from_string( '9007199254740993' )->raw(), 'Beyond the JS safe range is still exact in PHP.' );
		self::assertSame( 0, DataValue::integer_from_string( '0' )->raw() );
		self::assertSame( -7, DataValue::integer_from_string( '-7' )->raw() );
	}

	/**
	 * Integer strings that must be rejected rather than cast.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function invalid_integer_strings(): iterable {
		yield 'above PHP_INT_MAX' => array( '9223372036854775808', 'webhook_craft_integer_overflow' );
		yield 'below PHP_INT_MIN' => array( '-9223372036854775809', 'webhook_craft_integer_overflow' );
		yield 'far above range' => array( '123456789012345678901234567890', 'webhook_craft_integer_overflow' );
		yield 'negative zero' => array( '-0', 'webhook_craft_invalid_integer' );
		yield 'leading zero' => array( '007', 'webhook_craft_invalid_integer' );
		yield 'plus sign' => array( '+1', 'webhook_craft_invalid_integer' );
		yield 'fraction' => array( '1.0', 'webhook_craft_invalid_integer' );
		yield 'exponent' => array( '1e3', 'webhook_craft_invalid_integer' );
		yield 'whitespace' => array( ' 1', 'webhook_craft_invalid_integer' );
		yield 'trailing newline' => array( "1\n", 'webhook_craft_invalid_integer' );
		yield 'empty' => array( '', 'webhook_craft_invalid_integer' );
	}

	#[DataProvider( 'invalid_integer_strings' )]
	public function test_integer_from_string_rejects_non_canonical_or_overflowing_input( string $input, string $code ): void {
		$this->expectExceptionObject( new InvalidArgumentException( $code ) );
		DataValue::integer_from_string( $input );
	}

	public function test_list_must_be_contiguous(): void {
		$this->expectException( InvalidArgumentException::class );
		DataValue::list_of( array( 1 => DataValue::integer( 1 ) ) );
	}

	public function test_numeric_string_object_keys_stay_strings_and_objects(): void {
		// PHP stores these keys as integers 0, 1042 and 1043; the object must still report the
		// exact original key text and stay an object, never a list.
		$value = DataValue::object_of(
			array(
				'0'    => DataValue::string( 'zero' ),
				'1042' => DataValue::integer( 2 ),
				'1043' => DataValue::integer( 1 ),
			)
		);

		self::assertSame( ValueType::OBJECT, $value->type() );
		self::assertSame( array( '0', '1042', '1043' ), $value->object_keys() );
		self::assertSame( 2, $value->object_get( '1042' )->raw() );
		self::assertTrue( $value->object_get( '1044' )->is_missing() );
		self::assertTrue( $value->object_get( '01042' )->is_missing(), 'Key text must match exactly.' );
		self::assertFalse( $value->equals( DataValue::list_of( array( DataValue::string( 'zero' ) ) ) ) );
	}

	public function test_mixed_key_types_preserve_text_and_order(): void {
		$value = DataValue::object_of(
			array(
				'name' => DataValue::string( 'a' ),
				'7'    => DataValue::string( 'b' ),
				''     => DataValue::string( 'c' ),
				'-5'   => DataValue::string( 'd' ),
				'05'   => DataValue::string( 'e' ),
				'1.5'  => DataValue::string( 'f' ),
			)
		);

		self::assertSame( array( 'name', '7', '', '-5', '05', '1.5' ), $value->object_keys() );
	}

	public function test_object_entries_preserve_order_and_compare_order_sensitively(): void {
		$ab = DataValue::object_from_entries(
			array(
				array( 'b', DataValue::integer( 1 ) ),
				array( 'a', DataValue::integer( 2 ) ),
			)
		);
		$ba = DataValue::object_from_entries(
			array(
				array( 'a', DataValue::integer( 2 ) ),
				array( 'b', DataValue::integer( 1 ) ),
			)
		);

		self::assertSame( array( 'b', 'a' ), $ab->object_keys() );
		self::assertFalse( $ab->equals( $ba ) );
	}

	public function test_decoded_json_object_with_numeric_keys_round_trips(): void {
		$decoded = json_decode( '{"0":"x","1042":{"1043":[]},"name":{}}', false, 512, JSON_THROW_ON_ERROR );
		$value   = $this->from_json( $decoded );

		self::assertSame( array( '0', '1042', 'name' ), $value->object_keys() );
		$nested = $value->object_get( '1042' );
		self::assertSame( ValueType::OBJECT, $nested->type() );
		self::assertSame( array( '1043' ), $nested->object_keys() );
		self::assertSame( ValueType::LIST, $nested->object_get( '1043' )->type() );
		self::assertSame( array(), $nested->object_get( '1043' )->list_items() );
		self::assertSame( ValueType::OBJECT, $value->object_get( 'name' )->type() );
		self::assertSame( array(), $value->object_get( 'name' )->object_entries() );
	}

	public function test_nested_objects_and_lists_keep_their_kinds(): void {
		$value = DataValue::object_of(
			array(
				'items' => DataValue::list_of(
					array(
						DataValue::object_of( array( '0' => DataValue::null() ) ),
						DataValue::list_of( array() ),
						DataValue::object_of( array() ),
					)
				),
			)
		);

		$items = $value->object_get( 'items' )->list_items();
		self::assertSame( ValueType::OBJECT, $items[0]->type() );
		self::assertSame( array( '0' ), $items[0]->object_keys() );
		self::assertSame( ValueType::NULL, $items[0]->object_get( '0' )->type() );
		self::assertSame( ValueType::LIST, $items[1]->type() );
		self::assertSame( ValueType::OBJECT, $items[2]->type() );
	}

	public function test_duplicate_object_keys_are_rejected(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_object_key_duplicate' ) );
		DataValue::object_from_entries(
			array(
				array( '1042', DataValue::integer( 1 ) ),
				array( '1042', DataValue::integer( 2 ) ),
			)
		);
	}

	/**
	 * Malformed entry lists.
	 *
	 * @return iterable<string, array{array<int|string, mixed>, string}>
	 */
	public static function malformed_entries(): iterable {
		yield 'integer key' => array( array( array( 1042, DataValue::integer( 1 ) ) ), 'webhook_craft_object_entry_invalid' );
		yield 'not a pair' => array( array( array( 'a' ) ), 'webhook_craft_object_entry_invalid' );
		$named_pair = array(
			'key'   => 'a',
			'value' => DataValue::null(),
		);
		yield 'named pair' => array( array( $named_pair ), 'webhook_craft_object_entry_invalid' );
		yield 'entries not a list' => array( array( 'a' => array( 'a', DataValue::null() ) ), 'webhook_craft_object_entries_not_list' );
		yield 'raw member' => array( array( array( 'a', 'raw' ) ), 'webhook_craft_member_not_data_value' );
		yield 'missing member' => array( array( array( 'a', DataValue::missing() ) ), 'webhook_craft_member_missing' );
	}

	/**
	 * Covers malformed entries.
	 *
	 * @param array<int|string, mixed> $entries Entries.
	 * @param string                   $code    Expected error code.
	 */
	#[DataProvider( 'malformed_entries' )]
	public function test_malformed_object_entries_are_rejected( array $entries, string $code ): void {
		$this->expectExceptionObject( new InvalidArgumentException( $code ) );
		DataValue::object_from_entries( $entries );
	}

	public function test_containers_are_immutable(): void {
		$value         = DataValue::object_of( array( '1042' => DataValue::integer( 1 ) ) );
		$entries       = $value->object_entries();
		$entries[0][0] = 'changed';
		$entries[]     = array( 'extra', DataValue::null() );

		self::assertSame( array( '1042' ), $value->object_keys() );

		$list    = DataValue::list_of( array( DataValue::integer( 1 ) ) );
		$items   = $list->list_items();
		$items[] = DataValue::integer( 2 );

		self::assertCount( 1, $list->list_items() );
	}

	public function test_container_accessors_reject_the_wrong_kind(): void {
		$this->expectException( LogicException::class );
		DataValue::list_of( array() )->object_entries();
	}

	public function test_scalar_patterns_reject_trailing_newlines(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_invalid_decimal' ) );
		DataValue::decimal( "849.00\n" );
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
	 * Converts a json_decode() result (objects as stdClass) into a DataValue, the way a
	 * Phase 1 decoder is expected to: objects through entries, integers only, no floats.
	 *
	 * @param mixed $decoded Decoded JSON.
	 */
	private function from_json( mixed $decoded ): DataValue {
		if ( $decoded instanceof \stdClass ) {
			$entries = array();
			foreach ( get_object_vars( $decoded ) as $key => $member ) {
				$entries[] = array( (string) $key, $this->from_json( $member ) );
			}

			return DataValue::object_from_entries( $entries );
		}

		if ( is_array( $decoded ) ) {
			return DataValue::list_of( array_map( fn ( mixed $item ): DataValue => $this->from_json( $item ), $decoded ) );
		}

		if ( is_string( $decoded ) ) {
			return DataValue::string( $decoded );
		}

		if ( is_int( $decoded ) ) {
			return DataValue::integer( $decoded );
		}

		if ( is_bool( $decoded ) ) {
			return DataValue::boolean( $decoded );
		}

		self::assertNull( $decoded, 'Fractional JSON numbers are not part of the contract.' );

		return DataValue::null();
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
