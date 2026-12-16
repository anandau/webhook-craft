<?php
/**
 * Differential and generated-input tests for the strict JSON decoder.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Json;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;

/**
 * Compares StrictJsonDecoder with ext/json on deterministic generated and mutated inputs
 * (ADR-0011). ext/json is the oracle for RFC 8259 validity; the decoder may additionally
 * reject only for its documented, intentional restrictions.
 */
final class StrictJsonDecoderDifferentialTest extends TestCase {

	private const SEED = 20261216;

	/**
	 * Codes the decoder may return for input that ext/json accepts.
	 */
	private const INTENTIONAL = array(
		'webhook_craft_json_number_not_integer',
		'webhook_craft_json_negative_zero',
		'webhook_craft_json_number_out_of_range',
		'webhook_craft_json_duplicate_key',
		'webhook_craft_json_too_deep',
		'webhook_craft_json_too_many_values',
		'webhook_craft_json_too_large',
	);

	private const ALPHABET = array( 'a', 'Z', '0', '9', ' ', '"', '\\', '/', "\n", "\t", "\x00", "\x1f", "\x7f", 'é', '×', '😀', "\u{2028}", '中', '{', '}', '[', ']', ':', ',', '~' );

	private const MUTATIONS = array( '"', '\\', ',', ':', '{', '}', '[', ']', '0', '-', '.', 'e', ' ', "\x00", "\xff", "\xc3", 'u', '1', 'n', '/' );

	/**
	 * Decoder shared by every case, so reuse after errors is exercised throughout.
	 *
	 * @var StrictJsonDecoder|null
	 */
	private static ?StrictJsonDecoder $decoder = null;

	/**
	 * The shared decoder.
	 */
	private static function decoder(): StrictJsonDecoder {
		if ( null === self::$decoder ) {
			self::$decoder = StrictJsonDecoder::for_configuration();
		}

		return self::$decoder;
	}

	/**
	 * Decodes with ours: the value, or the rejection code.
	 *
	 * @param string $json JSON.
	 * @return DataValue|string
	 */
	private static function ours( string $json ): DataValue|string {
		try {
			return self::decoder()->decode( $json );
		} catch ( JsonDecodeException $e ) {
			return $e->getMessage();
		} catch ( Throwable $e ) {
			self::fail( 'Unexpected ' . get_class( $e ) . ' for input ' . bin2hex( $json ) );
		}
	}

	/**
	 * Decodes with ext/json (associative, so every key form is accepted).
	 *
	 * @param string $json JSON.
	 * @return array{0: bool, 1: mixed}
	 */
	private static function native( string $json ): array {
		$value = json_decode( $json, true, 512 );

		return array( JSON_ERROR_NONE === json_last_error(), $value );
	}

	/**
	 * Semantic equality between a DataValue and an ext/json associative value.
	 *
	 * @param DataValue $ours   Ours.
	 * @param mixed     $native Native.
	 */
	private static function same( DataValue $ours, mixed $native ): bool {
		$type = $ours->type();

		if ( ValueType::OBJECT === $type ) {
			if ( ! is_array( $native ) || count( $native ) !== count( $ours->object_entries() ) ) {
				return false;
			}

			$native_keys = array_map( 'strval', array_keys( $native ) );
			if ( $native_keys !== $ours->object_keys() ) {
				return false;
			}

			foreach ( $ours->object_entries() as $entry ) {
				if ( ! self::same( $entry[1], $native[ $entry[0] ] ) ) {
					return false;
				}
			}

			return true;
		}

		if ( ValueType::LIST === $type ) {
			if ( ! is_array( $native ) || ! array_is_list( $native ) || count( $native ) !== count( $ours->list_items() ) ) {
				return false;
			}

			foreach ( $ours->list_items() as $index => $item ) {
				if ( ! self::same( $item, $native[ $index ] ) ) {
					return false;
				}
			}

			return true;
		}

		return $ours->raw() === $native;
	}

	/**
	 * Random value inside the supported subset, as a native PHP value for json_encode.
	 *
	 * @param int $depth Remaining depth.
	 */
	private static function random_value( int $depth ): mixed {
		$kind = mt_rand( 0, $depth > 0 ? 7 : 4 );

		switch ( $kind ) {
			case 0:
				return null;
			case 1:
				return 1 === mt_rand( 0, 1 );
			case 2:
				$boundaries = array( 0, 1, -1, 1042, 9007199254740991, -9007199254740991 );

				return 0 === mt_rand( 0, 2 ) ? $boundaries[ mt_rand( 0, 5 ) ] : mt_rand( -2147483647, 2147483647 );
			case 3:
			case 4:
				return self::random_string( false );
			case 5:
				$list  = array();
				$count = mt_rand( 0, 4 );
				for ( $index = 0; $index < $count; $index++ ) {
					$list[] = self::random_value( $depth - 1 );
				}

				return $list;
			default:
				$object = new stdClass();
				$count  = mt_rand( 0, 4 );
				for ( $index = 0; $index < $count; $index++ ) {
					$object->{ self::random_key() } = self::random_value( $depth - 1 );
				}

				return $object;
		}
	}

	/**
	 * Random UTF-8 string from the test alphabet.
	 *
	 * @param bool $as_key Whether NUL must be avoided (ext/json cannot use it as a property name).
	 */
	private static function random_string( bool $as_key ): string {
		$text   = '';
		$length = mt_rand( 0, 8 );
		for ( $index = 0; $index < $length; $index++ ) {
			$character = self::ALPHABET[ mt_rand( 0, count( self::ALPHABET ) - 1 ) ];
			if ( $as_key && "\x00" === $character ) {
				continue;
			}
			$text .= $character;
		}

		return $text;
	}

	/**
	 * Random object key, including numeric strings.
	 */
	private static function random_key(): string {
		$numeric = array( '0', '1', '1042', '-5', '01', '9007199254740993' );

		return 0 === mt_rand( 0, 3 ) ? $numeric[ mt_rand( 0, 5 ) ] : self::random_string( true );
	}

	/**
	 * Generated valid documents, encoded with varying ext/json flags.
	 *
	 * @return list<string>
	 */
	private static function generated_documents(): array {
		mt_srand( self::SEED );

		$flag_sets = array(
			0,
			JSON_UNESCAPED_UNICODE,
			JSON_UNESCAPED_SLASHES,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
		);

		$documents = array();
		for ( $index = 0; $index < 300; $index++ ) {
			$documents[] = (string) json_encode( self::random_value( 5 ), $flag_sets[ $index % count( $flag_sets ) ] | JSON_THROW_ON_ERROR );
		}

		return $documents;
	}

	public function test_generated_valid_documents_match_ext_json_and_round_trip(): void {
		$serializer = JsonSerializer::for_payloads();

		foreach ( self::generated_documents() as $index => $json ) {
			$native = self::native( $json );
			self::assertTrue( $native[0], 'Generator produced invalid JSON #' . $index );

			// The generator stays inside the supported subset and never repeats a key.
			$ours = self::ours( $json );
			self::assertInstanceOf( DataValue::class, $ours, 'Rejected supported document #' . $index . ': ' . $json );

			self::assertTrue( self::same( $ours, $native[1] ), 'Semantic mismatch #' . $index . ': ' . $json );

			$serialized = $serializer->serialize( $ours );
			self::assertSame( $native[1], json_decode( $serialized, true, 512, JSON_THROW_ON_ERROR ), 'Round trip #' . $index );
			self::assertTrue( self::decoder()->decode( $serialized )->equals( $ours ), 'Re-decode #' . $index );
		}
	}

	public function test_mutated_documents_never_accept_what_ext_json_rejects(): void {
		$documents = self::generated_documents();
		mt_srand( self::SEED + 1 );

		$rejected = 0;
		foreach ( $documents as $index => $json ) {
			for ( $round = 0; $round < 6; $round++ ) {
				$mutated = self::mutate( $json );
				$native  = self::native( $mutated );
				$ours    = self::ours( $mutated );
				$label   = '#' . $index . '/' . $round . ' ' . bin2hex( $mutated );

				if ( ! $native[0] ) {
					self::assertIsString( $ours, 'Accepted input ext/json rejects: ' . $label );
					++$rejected;
					continue;
				}

				if ( is_string( $ours ) ) {
					self::assertContains( $ours, self::INTENTIONAL, 'Unexpected rejection ' . $ours . ': ' . $label );
					continue;
				}

				self::assertTrue( self::same( $ours, $native[1] ), 'Semantic mismatch: ' . $label );
			}
		}

		self::assertGreaterThan( 500, $rejected, 'The mutations exercise rejection paths.' );
	}

	/**
	 * Applies one random byte-level mutation.
	 *
	 * @param string $json JSON.
	 */
	private static function mutate( string $json ): string {
		$length   = strlen( $json );
		$position = mt_rand( 0, max( 0, $length - 1 ) );
		$byte     = self::MUTATIONS[ mt_rand( 0, count( self::MUTATIONS ) - 1 ) ];

		switch ( mt_rand( 0, 4 ) ) {
			case 0:
				return substr( $json, 0, $position );
			case 1:
				return substr( $json, 0, $position ) . substr( $json, $position + 1 );
			case 2:
				return substr( $json, 0, $position ) . $byte . substr( $json, $position );
			case 3:
				return substr( $json, 0, $position + 1 ) . substr( $json, $position );
			default:
				return substr( $json, 0, $position ) . $byte . substr( $json, $position + 1 );
		}
	}

	/**
	 * Hand-picked inputs compared with ext/json.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function differential_cases(): iterable {
		$cases = array(
			// Unicode, supplementary characters and escaped keys.
			'raw supplementary'      => '"😀"',
			'escaped supplementary'  => '"\\ud83d\\ude00"',
			'uppercase escape'       => '"\\uD83D\\uDE00"',
			'escaped key'            => '{"\\u00e9t\\u00e9":1}',
			'escaped slash key'      => '{"a\\/b":1}',
			'NUL in value'           => '"a\\u0000b"',
			'line separator'         => "\"\u{2028}\"",
			// Malformed surrogates.
			'high then high'         => '"\\ud83d\\ud83d"',
			'low first'              => '"\\ude00\\ud83d"',
			'high then text'         => '"\\ud83dx"',
			'high at end'            => '"\\ud83d',
			'high then short escape' => '"\\ud83d\\u12"',
			// Invalid UTF-8.
			'truncated two-byte'     => "\"\xC3\"",
			'truncated four-byte'    => "\"\xF0\x9F\x98\"",
			'overlong slash'         => "\"\xC0\xAF\"",
			'encoded surrogate'      => "\"\xED\xB0\x80\"",
			'beyond U+10FFFF'        => "\"\xF4\x90\x80\x80\"",
			'lone continuation'      => "\"\x80\"",
			'0xFF byte'              => "\"\xFF\"",
			'invalid byte in key'    => "{\"\xFE\":1}",
			// Malformed numbers.
			'double zero'            => '00',
			'leading zero fraction'  => '01.5',
			'bare minus'             => '-',
			'double minus'           => '--1',
			'plus'                   => '+1',
			'trailing dot'           => '1.',
			'leading dot'            => '.1',
			'bare exponent'          => '1e',
			'signed bare exponent'   => '1e+',
			'underscore'             => '1_000',
			'infinity'               => 'Infinity',
			'negative infinity'      => '-Infinity',
			'not a number'           => 'NaN',
			'fraction and exponent'  => '1.0e-5',
			'negative zero'          => '-0',
			'negative zero fraction' => '-0.0',
			'just beyond safe'       => '9007199254740992',
			'beyond int64'           => '9223372036854775808',
			// Trailing content.
			'two numbers'            => '1 2',
			'object then text'       => '{}x',
			'list then comma'        => '[] ,',
			'two literals'           => 'null null',
			'literal then NUL'       => "true\x00",
			'whitespace only after'  => "[1] \t\r\n",
			// Duplicate keys in different spellings.
			'escaped duplicate'      => '{"é":1,"\\u00e9":2}',
			'surrogate duplicate'    => '{"😀":1,"\\ud83d\\ude00":2}',
			'slash duplicate'        => '{"a/b":1,"a\\/b":2}',
			'numeric duplicate'      => '{"1":1,"\\u0031":2}',
			'nested duplicate'       => '[{"x":{"k":1,"k":2}}]',
			'not a duplicate'        => '{"1":1,"01":2,"1.0":3}',
		);

		foreach ( $cases as $name => $json ) {
			yield $name => array( $json );
		}
	}

	#[DataProvider( 'differential_cases' )]
	public function test_hand_picked_inputs_agree_with_ext_json( string $json ): void {
		$native = self::native( $json );
		$ours   = self::ours( $json );

		if ( ! $native[0] ) {
			self::assertIsString( $ours, 'Accepted input ext/json rejects.' );

			return;
		}

		if ( is_string( $ours ) ) {
			self::assertContains( $ours, self::INTENTIONAL );

			return;
		}

		self::assertTrue( self::same( $ours, $native[1] ) );
	}

	public function test_duplicate_spellings_are_rejected_and_distinct_keys_are_kept(): void {
		foreach ( array( '{"é":1,"\\u00e9":2}', '{"😀":1,"\\ud83d\\ude00":2}', '{"a/b":1,"a\\/b":2}', '{"1":1,"\\u0031":2}' ) as $json ) {
			self::assertSame( 'webhook_craft_json_duplicate_key', self::ours( $json ), $json );
		}

		$distinct = self::ours( '{"1":1,"01":2,"1.0":3,"":4}' );
		self::assertInstanceOf( DataValue::class, $distinct );
		self::assertSame( array( '1', '01', '1.0', '' ), $distinct->object_keys() );
	}

	public function test_pathological_but_bounded_inputs(): void {
		// Deepest accepted nesting, alternating objects and lists.
		$open  = '';
		$close = '';
		for ( $level = 0; $level < 63; $level++ ) {
			$open .= 0 === $level % 2 ? '{"k":' : '[';
			$close = ( 0 === $level % 2 ? '}' : ']' ) . $close;
		}
		self::assertInstanceOf( DataValue::class, self::ours( $open . 'null' . $close ) );
		self::assertSame( 'webhook_craft_json_too_deep', self::ours( $open . '[null]' . $close ) );

		// Exactly the value-count limit: the list plus 19,999 elements.
		self::assertInstanceOf( DataValue::class, self::ours( '[' . implode( ',', array_fill( 0, 19999, 'null' ) ) . ']' ) );
		self::assertSame( 'webhook_craft_json_too_many_values', self::ours( '[' . implode( ',', array_fill( 0, 20000, 'null' ) ) . ']' ) );

		// Many escapes, a long key and many keys, all within the byte limit.
		$escaped = self::ours( '"' . str_repeat( '\\u00e9', 150000 ) . '"' );
		self::assertInstanceOf( DataValue::class, $escaped );
		self::assertSame( str_repeat( 'é', 150000 ), $escaped->raw() );

		$long_key = self::ours( '{"' . str_repeat( 'k', 100000 ) . '":1}' );
		self::assertInstanceOf( DataValue::class, $long_key );

		$keys = array();
		for ( $index = 0; $index < 10000; $index++ ) {
			$keys[] = '"' . $index . '":' . $index;
		}
		$many = self::ours( '{' . implode( ',', $keys ) . '}' );
		self::assertInstanceOf( DataValue::class, $many );
		self::assertCount( 10000, $many->object_keys() );
		self::assertSame( '9999', $many->object_keys()[9999] );
	}

	public function test_the_same_decoder_is_reusable_after_every_kind_of_error(): void {
		$failures = array( '{"a":1,"a":2}', "\"\xC3\"", '[1,', '1.5', '-0', '"\\ud83d"', str_repeat( '[', 70 ) );

		for ( $round = 0; $round < 20; $round++ ) {
			foreach ( $failures as $failure ) {
				self::assertIsString( self::ours( $failure ) );

				$valid = self::ours( '{"round":' . $round . ',"items":[{},[]]}' );
				self::assertInstanceOf( DataValue::class, $valid );
				self::assertSame( $round, $valid->object_get( 'round' )->raw() );
				self::assertSame( ValueType::OBJECT, $valid->object_get( 'items' )->list_items()[0]->type() );
			}
		}
	}
}
