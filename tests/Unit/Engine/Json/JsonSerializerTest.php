<?php
/**
 * JSON serializer tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Json;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonEncodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Covers ADR-0008/0009 serialization: containers, keys, numbers, escaping and limits.
 */
final class JsonSerializerTest extends TestCase {

	/**
	 * Serializes with payload limits.
	 *
	 * @param DataValue $value Value.
	 */
	private function serialize( DataValue $value ): string {
		return JsonSerializer::for_payloads()->serialize( $value );
	}

	public function test_empty_object_and_list_stay_distinct(): void {
		self::assertSame( '{}', $this->serialize( DataValue::object_of( array() ) ) );
		self::assertSame( '[]', $this->serialize( DataValue::list_of( array() ) ) );
		self::assertSame(
			'{"o":{},"l":[]}',
			$this->serialize(
				DataValue::object_of(
					array(
						'o' => DataValue::object_of( array() ),
						'l' => DataValue::list_of( array() ),
					)
				)
			)
		);
	}

	public function test_preserves_entry_order_and_numeric_string_keys(): void {
		$value = DataValue::object_from_entries(
			array(
				array( '1043', DataValue::integer( 1 ) ),
				array( '0', DataValue::integer( 2 ) ),
				array( 'b', DataValue::integer( 3 ) ),
				array( 'a', DataValue::integer( 4 ) ),
			)
		);

		self::assertSame( '{"1043":1,"0":2,"b":3,"a":4}', $this->serialize( $value ) );

		// An object whose keys are 0..n-1 must not turn into a JSON list.
		$listlike = DataValue::object_of(
			array(
				'0' => DataValue::string( 'a' ),
				'1' => DataValue::string( 'b' ),
			)
		);
		self::assertSame( '{"0":"a","1":"b"}', $this->serialize( $listlike ) );
	}

	public function test_scalars_keep_exact_types(): void {
		$value = DataValue::list_of(
			array(
				DataValue::null(),
				DataValue::boolean( false ),
				DataValue::boolean( true ),
				DataValue::integer( 0 ),
				DataValue::string( '' ),
				DataValue::decimal( '849.00' ),
				DataValue::decimal( '-0.01' ),
				DataValue::datetime( '2026-12-16T11:30:00.123+05:30' ),
				DataValue::integer( PHP_INT_MAX ),
				DataValue::integer( PHP_INT_MIN ),
			)
		);

		self::assertSame(
			'[null,false,true,0,"","849.00","-0.01","2026-12-16T11:30:00.123+05:30",9223372036854775807,-9223372036854775808]',
			$this->serialize( $value )
		);
	}

	public function test_escapes_strings_and_keys_per_rfc_8259(): void {
		$text  = "quote\" backslash\\ slash/ nl\n cr\r tab\t ff\x0c bs\x08 nul\x00 us\x1f del\x7f ls\u{2028} ps\u{2029} é 😀 × <&>";
		$value = DataValue::object_of( array( "k\"\n" => DataValue::string( $text ) ) );
		$json  = $this->serialize( $value );

		self::assertSame(
			'{"k\\"\\n":"quote\\" backslash\\\\ slash/ nl\\n cr\\r tab\\t ff\\f bs\\b nul\\u0000 us\\u001f del' . "\x7f" . ' ls\\u2028 ps\\u2029 é 😀 × <&>"}',
			$json
		);

		// ext/json is an independent oracle for the escaping.
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( array( "k\"\n" => $text ), $decoded );
	}

	public function test_rejects_the_missing_sentinel_with_its_path(): void {
		$value = DataValue::object_of(
			array(
				'items' => DataValue::list_of( array( DataValue::object_of( array( 'name' => DataValue::string( 'x' ) ) ) ) ),
			)
		);
		self::assertSame( '{"items":[{"name":"x"}]}', $this->serialize( $value ) );

		try {
			$this->serialize( DataValue::missing() );
			self::fail( 'Serialized missing.' );
		} catch ( JsonEncodeException $e ) {
			self::assertSame( 'webhook_craft_json_missing_value', $e->getMessage() );
			self::assertSame( '', $e->pointer );
		}
	}

	public function test_rejects_invalid_utf8_in_values_and_keys(): void {
		foreach ( array(
			array( DataValue::list_of( array( DataValue::string( "ok\xC3\x28" ) ) ), '/0' ),
			array( DataValue::object_of( array( "bad\xFF" => DataValue::null() ) ), '' ),
			array( DataValue::object_of( array( 'ok' => DataValue::object_of( array( "bad\xFF" => DataValue::null() ) ) ) ), '/ok' ),
		) as $case ) {
			try {
				$this->serialize( $case[0] );
				self::fail( 'Serialized invalid UTF-8.' );
			} catch ( JsonEncodeException $e ) {
				self::assertSame( 'webhook_craft_json_invalid_utf8', $e->getMessage() );
				self::assertSame( $case[1], $e->pointer, 'A malformed key is reported at its parent.' );
				self::assertIsString( json_encode( array( 'pointer' => $e->pointer ), JSON_THROW_ON_ERROR ) );
			}
		}
	}

	public function test_enforces_the_byte_limit_exactly(): void {
		$serializer = new JsonSerializer( 10, 8 );

		self::assertSame( '"12345678"', $serializer->serialize( DataValue::string( '12345678' ) ) );

		$this->expectExceptionObject( new JsonEncodeException( 'webhook_craft_json_too_large', '' ) );
		$serializer->serialize( DataValue::string( '123456789' ) );
	}

	public function test_scalars_count_at_their_own_depth(): void {
		$serializer = new JsonSerializer( 1024, 2 );

		self::assertSame( '[1]', $serializer->serialize( DataValue::list_of( array( DataValue::integer( 1 ) ) ) ) );

		$this->expectExceptionObject( new JsonEncodeException( 'webhook_craft_json_too_deep', '/0/0' ) );
		$serializer->serialize( DataValue::list_of( array( DataValue::list_of( array( DataValue::integer( 1 ) ) ) ) ) );
	}

	public function test_rejects_oversized_strings_before_escaping_them(): void {
		$serializer = new JsonSerializer( 100, 8 );
		$value      = DataValue::object_of( array( 'note' => DataValue::string( str_repeat( '"', 1000000 ) ) ) );

		try {
			$serializer->serialize( $value );
			self::fail( 'Serialized an oversized string.' );
		} catch ( JsonEncodeException $e ) {
			self::assertSame( 'webhook_craft_json_too_large', $e->getMessage() );
			self::assertSame( '/note', $e->pointer );
		}

		$this->expectExceptionObject( new JsonEncodeException( 'webhook_craft_json_too_large', '/' . str_repeat( 'k', 200 ) ) );
		$serializer->serialize( DataValue::object_of( array( str_repeat( 'k', 200 ) => DataValue::null() ) ) );
	}

	public function test_enforces_the_depth_limit(): void {
		$serializer = new JsonSerializer( 1024, 2 );
		$nested     = DataValue::list_of( array( DataValue::list_of( array() ) ) );

		self::assertSame( '[[]]', $serializer->serialize( $nested ) );

		$this->expectExceptionObject( new JsonEncodeException( 'webhook_craft_json_too_deep', '/0/0' ) );
		$serializer->serialize( DataValue::list_of( array( $nested ) ) );
	}

	public function test_fixtures_round_trip_losslessly(): void {
		$decoder = StrictJsonDecoder::for_configuration();

		foreach ( array( 'tests/Fixtures/flows/order-pilot.v1.json', 'tests/Fixtures/expected/order-pilot.payload.json', 'tests/Fixtures/samples/order-1042.synthetic.json' ) as $fixture ) {
			$original = PilotCatalog::fixture( $fixture );
			$value    = $decoder->decode( $original );
			$json     = $this->serialize( $value );

			self::assertTrue( $decoder->decode( $json )->equals( $value ), $fixture );
			self::assertEquals( json_decode( $original ), json_decode( $json ), $fixture );
			self::assertSame( $json, $this->serialize( $decoder->decode( $json ) ), 'Serialization is canonical: ' . $fixture );
		}
	}

	public function test_expected_pilot_payload_is_byte_exact_after_canonical_serialization(): void {
		$decoder = StrictJsonDecoder::for_configuration();
		$json    = $this->serialize( $decoder->decode( PilotCatalog::fixture( 'tests/Fixtures/expected/order-pilot.payload.json' ) ) );

		self::assertSame(
			'{"order_number":"1042","customer_name":"ramesh sharma","phone":"+919876543210","total":"849.00","currency":"INR",'
			. '"items":[{"name":"Ker Sangri Pickle","qty":2},{"name":"Lahsun Chutney","qty":1}],'
			. '"product_summary":"Ker Sangri Pickle × 2\\nLahsun Chutney × 1"}',
			$json
		);
	}
}
