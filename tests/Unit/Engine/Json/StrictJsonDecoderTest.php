<?php
/**
 * Strict JSON decoder tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Json;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Covers ADR-0011: structure, keys, duplicates, UTF-8, numbers, escapes and limits.
 */
final class StrictJsonDecoderTest extends TestCase {

	/**
	 * Decodes with configuration limits.
	 *
	 * @param string $json JSON.
	 */
	private function decode( string $json ): DataValue {
		return StrictJsonDecoder::for_configuration()->decode( $json );
	}

	/**
	 * Asserts a rejection code and offset.
	 *
	 * @param string   $json   JSON.
	 * @param string   $code   Expected code.
	 * @param int|null $offset Expected byte offset, if asserted.
	 */
	private function assert_rejected( string $json, string $code, ?int $offset = null ): void {
		try {
			$this->decode( $json );
			self::fail( 'Accepted: ' . $code );
		} catch ( JsonDecodeException $e ) {
			self::assertSame( $code, $e->getMessage() );
			if ( null !== $offset ) {
				self::assertSame( $offset, $e->offset );
			}
		}
	}

	public function test_preserves_null_false_zero_and_empty_values(): void {
		$value = $this->decode( '{"n":null,"f":false,"z":0,"s":"","o":{},"l":[]}' );

		self::assertSame( ValueType::NULL, $value->object_get( 'n' )->type() );
		self::assertFalse( $value->object_get( 'f' )->raw() );
		self::assertSame( 0, $value->object_get( 'z' )->raw() );
		self::assertSame( '', $value->object_get( 's' )->raw() );
		self::assertSame( ValueType::OBJECT, $value->object_get( 'o' )->type() );
		self::assertSame( array(), $value->object_get( 'o' )->object_entries() );
		self::assertSame( ValueType::LIST, $value->object_get( 'l' )->type() );
		self::assertSame( array(), $value->object_get( 'l' )->list_items() );
		self::assertTrue( $value->object_get( 'absent' )->is_missing() );
	}

	public function test_top_level_scalars_and_empty_containers(): void {
		self::assertSame( ValueType::OBJECT, $this->decode( '{}' )->type() );
		self::assertSame( ValueType::LIST, $this->decode( ' [ ] ' )->type() );
		self::assertTrue( $this->decode( 'true' )->raw() );
		self::assertSame( 'x', $this->decode( '"x"' )->raw() );
		self::assertSame( ValueType::NULL, $this->decode( "\t\r\n null \n" )->type() );
	}

	public function test_numeric_string_keys_stay_strings_in_order(): void {
		$value = $this->decode( '{"1043":1,"0":2,"1042":{"9":[]},"":3}' );

		self::assertSame( array( '1043', '0', '1042', '' ), $value->object_keys() );
		self::assertSame( array( '9' ), $value->object_get( '1042' )->object_keys() );
	}

	public function test_rejects_duplicate_keys_at_any_depth(): void {
		$this->assert_rejected( '{"a":1,"a":2}', 'webhook_craft_json_duplicate_key', 7 );
		$this->assert_rejected( '{"x":[{"k":1,"k":1}]}', 'webhook_craft_json_duplicate_key' );
		$this->assert_rejected( '{"1042":1,"1042":2}', 'webhook_craft_json_duplicate_key' );
		$this->assert_rejected( '{"a":1,"a":2}', 'webhook_craft_json_duplicate_key' );
	}

	public function test_same_key_in_sibling_objects_is_allowed(): void {
		$value = $this->decode( '[{"a":1},{"a":2}]' );

		self::assertCount( 2, $value->list_items() );
	}

	/**
	 * Malformed documents.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function malformed(): iterable {
		yield 'empty' => array( '', 'webhook_craft_json_unexpected_end' );
		yield 'whitespace only' => array( '   ', 'webhook_craft_json_unexpected_end' );
		yield 'trailing comma in object' => array( '{"a":1,}', 'webhook_craft_json_expected_key' );
		yield 'trailing comma in list' => array( '[1,]', 'webhook_craft_json_unexpected_character' );
		yield 'missing colon' => array( '{"a" 1}', 'webhook_craft_json_expected_colon' );
		yield 'unquoted key' => array( '{a:1}', 'webhook_craft_json_expected_key' );
		yield 'single quotes' => array( "{'a':1}", 'webhook_craft_json_expected_key' );
		yield 'unclosed object' => array( '{"a":1', 'webhook_craft_json_expected_comma_or_end' );
		yield 'unclosed list' => array( '[1', 'webhook_craft_json_expected_comma_or_end' );
		yield 'unterminated string' => array( '"abc', 'webhook_craft_json_unterminated_string' );
		yield 'trailing content' => array( '{} {}', 'webhook_craft_json_trailing_content' );
		yield 'comment' => array( '{"a":1 /* c */}', 'webhook_craft_json_expected_comma_or_end' );
		yield 'bare word' => array( 'nul', 'webhook_craft_json_unexpected_character' );
		yield 'uppercase literal' => array( 'TRUE', 'webhook_craft_json_unexpected_character' );
		yield 'raw newline in string' => array( "\"a\nb\"", 'webhook_craft_json_control_character' );
		yield 'raw tab in string' => array( "\"a\tb\"", 'webhook_craft_json_control_character' );
		yield 'invalid escape' => array( '"\\x41"', 'webhook_craft_json_invalid_escape' );
		yield 'short unicode escape' => array( '"\\u41"', 'webhook_craft_json_invalid_escape' );
		yield 'lone high surrogate' => array( '"\\ud83d"', 'webhook_craft_json_invalid_surrogate' );
		yield 'lone low surrogate' => array( '"\\ude00"', 'webhook_craft_json_invalid_surrogate' );
		yield 'high surrogate then non-low' => array( '"\\ud83d\\u0041"', 'webhook_craft_json_invalid_surrogate' );
		yield 'byte order mark' => array( "\xEF\xBB\xBF{}", 'webhook_craft_json_unexpected_character' );
		yield 'invalid UTF-8' => array( "\"\xC3\x28\"", 'webhook_craft_json_invalid_utf8' );
		yield 'overlong UTF-8' => array( "\"\xC0\xAF\"", 'webhook_craft_json_invalid_utf8' );
		yield 'UTF-16 surrogate encoded in UTF-8' => array( "\"\xED\xA0\x80\"", 'webhook_craft_json_invalid_utf8' );
	}

	#[DataProvider( 'malformed' )]
	public function test_rejects_malformed_json( string $json, string $code ): void {
		$this->assert_rejected( $json, $code );
	}

	public function test_decodes_escapes_and_unicode(): void {
		$value = $this->decode( '"q\\"b\\\\s\\/n\\nt\\tr\\rf\\fb\\bu\\u00e9e\\ud83d\\ude00z\\u0000"' );

		self::assertSame( "q\"b\\s/n\nt\tr\rf\x0cb\x08u\u{e9}e\u{1F600}z\x00", $value->raw() );
		self::assertSame( 'Ker Sangri Pickle × 2', $this->decode( '"Ker Sangri Pickle × 2"' )->raw() );
	}

	/**
	 * Rejected numbers.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function rejected_numbers(): iterable {
		yield 'fraction' => array( '1.5', 'webhook_craft_json_number_not_integer' );
		yield 'zero fraction' => array( '1.0', 'webhook_craft_json_number_not_integer' );
		yield 'exponent' => array( '1e3', 'webhook_craft_json_number_not_integer' );
		yield 'signed exponent' => array( '1E-2', 'webhook_craft_json_number_not_integer' );
		yield 'negative zero' => array( '-0', 'webhook_craft_json_negative_zero' );
		yield 'leading zero' => array( '01', 'webhook_craft_json_invalid_number' );
		yield 'plus sign' => array( '+1', 'webhook_craft_json_unexpected_character' );
		yield 'bare minus' => array( '-', 'webhook_craft_json_invalid_number' );
		yield 'leading dot' => array( '.5', 'webhook_craft_json_unexpected_character' );
		yield 'trailing dot' => array( '5.', 'webhook_craft_json_trailing_content' );
		yield 'beyond safe max' => array( '9007199254740992', 'webhook_craft_json_number_out_of_range' );
		yield 'beyond safe min' => array( '-9007199254740992', 'webhook_craft_json_number_out_of_range' );
		yield 'beyond PHP range' => array( '123456789012345678901234567890', 'webhook_craft_json_number_out_of_range' );
		yield 'NaN' => array( 'NaN', 'webhook_craft_json_unexpected_character' );
		yield 'nested fraction' => array( '{"a":[1,{"b":2.5}]}', 'webhook_craft_json_number_not_integer' );
	}

	#[DataProvider( 'rejected_numbers' )]
	public function test_rejects_unsupported_numbers( string $json, string $code ): void {
		$this->assert_rejected( $json, $code );
	}

	public function test_accepts_safe_integer_boundaries(): void {
		self::assertSame( 9007199254740991, $this->decode( '9007199254740991' )->raw() );
		self::assertSame( -9007199254740991, $this->decode( '-9007199254740991' )->raw() );
		self::assertSame( 0, $this->decode( '0' )->raw() );
		self::assertSame( -7, $this->decode( '-7' )->raw() );
	}

	public function test_custom_range_is_exact_at_php_boundaries(): void {
		$decoder = new StrictJsonDecoder( 1024, 8, 100, PHP_INT_MIN, PHP_INT_MAX );

		self::assertSame( PHP_INT_MAX, $decoder->decode( (string) PHP_INT_MAX )->raw() );
		self::assertSame( PHP_INT_MIN, $decoder->decode( (string) PHP_INT_MIN )->raw() );

		$this->expectExceptionObject( new JsonDecodeException( 'webhook_craft_json_number_out_of_range', 0 ) );
		$decoder->decode( '9223372036854775808' );
	}

	public function test_enforces_byte_limit_before_parsing(): void {
		$decoder = new StrictJsonDecoder( 10, 8, 100, -100, 100 );

		self::assertSame( '12345678', $decoder->decode( '"12345678"' )->raw() );

		try {
			$decoder->decode( '"123456789"' );
			self::fail( 'Accepted 11 bytes.' );
		} catch ( JsonDecodeException $e ) {
			self::assertSame( 'webhook_craft_json_too_large', $e->getMessage() );
			self::assertSame( 0, $e->offset );
		}
	}

	public function test_enforces_depth_limit(): void {
		$decoder = new StrictJsonDecoder( 1024, 3, 100, -100, 100 );

		self::assertSame( ValueType::LIST, $decoder->decode( '[[[]]]' )->type() );

		$this->expectExceptionObject( new JsonDecodeException( 'webhook_craft_json_too_deep', 3 ) );
		$decoder->decode( '[[[[]]]]' );
	}

	public function test_enforces_value_count_limit(): void {
		$decoder = new StrictJsonDecoder( 1024, 8, 4, -100, 100 );

		self::assertCount( 3, $decoder->decode( '[1,2,3]' )->list_items() );

		$this->expectExceptionObject( new JsonDecodeException( 'webhook_craft_json_too_many_values', 7 ) );
		$decoder->decode( '[1,2,3,4]' );
	}

	public function test_configuration_limits_reject_oversized_input(): void {
		// The decoder's byte limit is the 1 MiB raw-input guard; the 256 KiB limit applies to
		// the canonical form in FlowValidator.
		self::assertSame( 262144, strlen( (string) $this->decode( '"' . str_repeat( 'a', 262144 ) . '"' )->raw() ) );
		$this->assert_rejected( '"' . str_repeat( 'a', 1048575 ) . '"', 'webhook_craft_json_too_large', 0 );
		$this->assert_rejected( str_repeat( '[', 65 ) . str_repeat( ']', 65 ), 'webhook_craft_json_too_deep' );
		self::assertSame( ValueType::LIST, $this->decode( str_repeat( '[', 64 ) . str_repeat( ']', 64 ) )->type() );
		$this->assert_rejected( str_repeat( '[', 64 ) . '1' . str_repeat( ']', 64 ), 'webhook_craft_json_too_deep', 64 );
		self::assertSame( ValueType::LIST, $this->decode( str_repeat( '[', 63 ) . '1' . str_repeat( ']', 63 ) )->type(), 'A scalar counts at its own depth: 64 is allowed.' );
	}

	public function test_decoder_is_reusable_after_an_error(): void {
		$decoder = StrictJsonDecoder::for_configuration();

		try {
			$decoder->decode( '{"a":1,"a":2}' );
		} catch ( JsonDecodeException $e ) {
			self::assertSame( 'webhook_craft_json_duplicate_key', $e->getMessage() );
		}

		self::assertSame( array( 'a' ), $decoder->decode( '{"a":1}' )->object_keys() );
	}

	public function test_decodes_every_fixture(): void {
		foreach ( array( 'tests/Fixtures/flows/order-pilot.v1.json', 'tests/Fixtures/expected/order-pilot.payload.json', 'tests/Fixtures/samples/order-1042.synthetic.json' ) as $fixture ) {
			$value = $this->decode( PilotCatalog::fixture( $fixture ) );
			self::assertSame( ValueType::OBJECT, $value->type(), $fixture );
		}
	}

	public function test_errors_never_contain_input(): void {
		try {
			$this->decode( '{"secret-token-value":1,"secret-token-value":2}' );
			self::fail( 'Accepted duplicate.' );
		} catch ( JsonDecodeException $e ) {
			self::assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}
}
