<?php
/**
 * Core transformer tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Transform;

use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Transform\CoreTransformers;
use WPVibes\WebhookCraft\Engine\Transform\TransformPipeline;
use WPVibes\WebhookCraft\Engine\Transform\Unicode\CaseMap;
use WPVibes\WebhookCraft\Tests\Support\CoreCatalog;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Covers every Phase 1 core transformer through the pipeline, against its row in the
 * docs/PHASE_1_PLAN.md matrix: Unicode, invalid input, overflow, missing and null.
 */
final class CoreTransformersTest extends TestCase {

	/**
	 * Runs one step and returns the result.
	 *
	 * @param string    $id      Transformer ID.
	 * @param DataValue $input   Input.
	 * @param string    $options Options JSON.
	 */
	private static function run_transform( string $id, DataValue $input, string $options = '{}' ): DataValue {
		$steps   = StrictJsonDecoder::for_configuration()->decode( '[{"id":' . json_encode( $id ) . ',"options":' . $options . '}]' );
		$context = EvaluationContext::create( new FixedClock(), 'en_US', new DateTimeZone( 'UTC' ) );

		return ( new TransformPipeline( CoreCatalog::create() ) )->apply( $input, $steps, Path::root()->with( 'transforms' ), $context );
	}

	/**
	 * Runs one step and returns `code@pointer` of the expected failure.
	 *
	 * @param string    $id      Transformer ID.
	 * @param DataValue $input   Input.
	 * @param string    $options Options JSON.
	 */
	private static function failure( string $id, DataValue $input, string $options = '{}' ): string {
		try {
			self::run_transform( $id, $input, $options );
		} catch ( EvaluationException $e ) {
			return $e->getMessage() . '@' . $e->pointer;
		}

		self::fail( $id . ' did not fail.' );
	}

	/**
	 * The JSON of a result, for compact assertions.
	 *
	 * @param DataValue $value Value.
	 */
	private static function json( DataValue $value ): string {
		return $value->is_missing() ? 'missing' : JsonSerializer::for_payloads()->serialize( $value );
	}

	/**
	 * A catalog example value with its declared type.
	 *
	 * @param mixed       $value Example value.
	 * @param string|null $type  Declared type for values whose JSON form is ambiguous.
	 */
	private static function example_value( mixed $value, mixed $type ): DataValue {
		if ( is_string( $value ) && is_string( $type ) ) {
			return match ( $type ) {
				'decimal'     => DataValue::decimal( $value ),
				'json_number' => DataValue::json_number( $value ),
				'datetime'    => DataValue::datetime( $value ),
				default       => DataValue::string( $value ),
			};
		}

		return match ( true ) {
			null === $value    => DataValue::null(),
			is_bool( $value )  => DataValue::boolean( $value ),
			is_int( $value )   => DataValue::integer( $value ),
			is_string( $value ) => DataValue::string( $value ),
			is_array( $value ) => DataValue::list_of( array_map( static fn ( mixed $item ): DataValue => self::example_value( $item, null ), array_values( $value ) ) ),
			default            => DataValue::missing(),
		};
	}

	public function test_core_set_matches_the_section_8_catalog(): void {
		$ids = array();
		foreach ( CoreTransformers::all() as $transformer ) {
			$ids[] = $transformer->definition()->id();
			self::assertSame( $transformer->definition(), $transformer->definition(), 'Definitions are built once.' );
		}

		// The Phase 1 matrix, plus the rest of ARCHITECTURE.md §8 (checkpoint 4A).
		self::assertSame(
			array( 'text.trim', 'text.upper', 'text.lower', 'text.replace', 'text.truncate', 'text.title', 'text.strip_html', 'text.split', 'text.default', 'value.map', 'type.string', 'type.integer', 'type.decimal', 'type.boolean', 'number.round', 'number.multiply', 'number.divide', 'number.minor_units', 'number.format', 'currency.format', 'number.to_json_number', 'date.format', 'date.timestamp', 'date.add', 'phone.normalize', 'collection.join', 'collection.count', 'collection.first', 'collection.last', 'collection.sum', 'collection.unique', 'json.stringify', 'url.encode' ),
			$ids
		);
	}

	public function test_text_trim_removes_unicode_whitespace_only(): void {
		self::assertSame( '"ramesh sharma"', self::json( self::run_transform( 'text.trim', DataValue::string( '  ramesh sharma ' ) ) ) );
		self::assertSame( '"Jodhpur"', self::json( self::run_transform( 'text.trim', DataValue::string( "\u{3000}\u{00A0}\t\nJodhpur\u{2029}\u{202F}" ) ) ) );
		self::assertSame( "\"a \u{00A0} b\"", self::json( self::run_transform( 'text.trim', DataValue::string( "a \u{00A0} b" ) ) ), 'Inner whitespace stays.' );
		self::assertSame( "\"\u{200B}x\u{200B}\"", self::json( self::run_transform( 'text.trim', DataValue::string( "\u{200B}x\u{200B}" ) ) ), 'Zero-width space is not whitespace.' );
		self::assertSame( '""', self::json( self::run_transform( 'text.trim', DataValue::string( " \u{2003} " ) ) ) );
	}

	public function test_case_mapping_is_unicode_and_locale_independent(): void {
		self::assertSame( '"JODHPUR"', self::json( self::run_transform( 'text.upper', DataValue::string( 'Jodhpur' ) ) ) );
		self::assertSame( '"jodhpur"', self::json( self::run_transform( 'text.lower', DataValue::string( 'JODHPUR' ) ) ) );
		self::assertSame( '"STRASSE ÉTÉ ΣΟΦΙΑ"', self::json( self::run_transform( 'text.upper', DataValue::string( 'straße été σοφια' ) ) ), 'Full mappings expand ß.' );
		self::assertSame( "\"i\u{0307}stanbul\"", self::json( self::run_transform( 'text.lower', DataValue::string( 'İSTANBUL' ) ) ), 'No Turkish locale rule.' );
		self::assertSame( '"σοφοσ"', self::json( self::run_transform( 'text.lower', DataValue::string( 'ΣΟΦΟΣ' ) ) ), 'No final sigma rule.' );
		self::assertSame( '"मारवाड़ी 123"', self::json( self::run_transform( 'text.upper', DataValue::string( 'मारवाड़ी 123' ) ) ), 'Caseless scripts and digits are unchanged.' );
		self::assertSame( '"𐐨"', self::json( self::run_transform( 'text.lower', DataValue::string( '𐐀' ) ) ), 'Supplementary planes.' );
		self::assertMatchesRegularExpression( '/^[0-9]+\.[0-9]+$/', CaseMap::UNICODE_VERSION );
	}

	public function test_text_replace_is_literal_and_bounded(): void {
		self::assertSame( '"A/B/C"', self::json( self::run_transform( 'text.replace', DataValue::string( 'A-B-C' ), '{"search":"-","replace":"/"}' ) ) );
		self::assertSame( '"a.c"', self::json( self::run_transform( 'text.replace', DataValue::string( 'a.c' ), '{"search":".*","replace":"x"}' ) ), 'No regular expressions.' );
		self::assertSame( '"ab"', self::json( self::run_transform( 'text.replace', DataValue::string( 'a—b' ), '{"search":"—","replace":""}' ) ), 'Multibyte search.' );
		self::assertSame( 'webhook_craft_option_out_of_range@/transforms/0/options', self::failure( 'text.replace', DataValue::string( 'x' ), '{"search":"","replace":"y"}' ) );
		self::assertSame( 'webhook_craft_option_required@/transforms/0/options', self::failure( 'text.replace', DataValue::string( 'x' ), '{"search":"x"}' ) );

		$large = DataValue::string( str_repeat( 'a', 300000 ) );
		self::assertSame( 'webhook_craft_value_too_large@/transforms/0', self::failure( 'text.replace', $large, '{"search":"a","replace":"bb"}' ) );
	}

	public function test_text_truncate_counts_code_points_including_the_suffix(): void {
		self::assertSame( '"Ker Sangr…"', self::json( self::run_transform( 'text.truncate', DataValue::string( 'Ker Sangri Pickle' ), '{"max_characters":10,"suffix":"…"}' ) ) );
		self::assertSame( '"Ker Sangri"', self::json( self::run_transform( 'text.truncate', DataValue::string( 'Ker Sangri' ), '{"max_characters":10,"suffix":"…"}' ) ), 'No suffix when nothing is cut.' );
		self::assertSame( '"मारवा"', self::json( self::run_transform( 'text.truncate', DataValue::string( 'मारवाड़ी' ), '{"max_characters":5}' ) ), 'Code points, not bytes.' );
		self::assertSame( '"😀😀"', self::json( self::run_transform( 'text.truncate', DataValue::string( '😀😀😀' ), '{"max_characters":2}' ) ) );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'text.truncate', DataValue::string( 'x' ), '{"max_characters":3,"suffix":"..."}' ), 'The suffix must leave room.' );
		self::assertStringStartsWith( 'webhook_craft_option_', self::failure( 'text.truncate', DataValue::string( 'x' ), '{"max_characters":0}' ) );
		self::assertStringStartsWith( 'webhook_craft_option_', self::failure( 'text.truncate', DataValue::string( 'x' ), '{"max_characters":10001}' ) );
	}

	public function test_text_default_replaces_missing_null_and_optionally_empty_text(): void {
		$options = '{"value":"Customer"}';

		self::assertSame( '"Customer"', self::json( self::run_transform( 'text.default', DataValue::missing(), $options ) ) );
		self::assertSame( '"Customer"', self::json( self::run_transform( 'text.default', DataValue::null(), $options ) ) );
		self::assertSame( '""', self::json( self::run_transform( 'text.default', DataValue::string( '' ), $options ) ) );
		self::assertSame( '"Customer"', self::json( self::run_transform( 'text.default', DataValue::string( '' ), '{"value":"Customer","when_empty_string":true}' ) ) );
		self::assertSame( 'false', self::json( self::run_transform( 'text.default', DataValue::boolean( false ), $options ) ), 'false is a value.' );
		self::assertSame( '0', self::json( self::run_transform( 'text.default', DataValue::integer( 0 ), $options ) ), '0 is a value.' );
		self::assertSame( '{"a":[]}', self::json( self::run_transform( 'text.default', DataValue::missing(), '{"value":{"a":[]}}' ) ), 'Any JSON value.' );
		self::assertSame( 'webhook_craft_option_required@/transforms/0/options', self::failure( 'text.default', DataValue::missing() ) );
	}

	public function test_value_map_matches_type_strictly(): void {
		$options = '{"pairs":[{"from":"cod","to":"Cash"},{"from":1,"to":"One"},{"from":null,"to":"None"}]}';

		self::assertSame( '"Cash"', self::json( self::run_transform( 'value.map', DataValue::string( 'cod' ), $options ) ) );
		self::assertSame( '"One"', self::json( self::run_transform( 'value.map', DataValue::integer( 1 ), $options ) ) );
		self::assertSame( '"None"', self::json( self::run_transform( 'value.map', DataValue::null(), $options ) ), 'null may be mapped.' );
		self::assertSame( 'webhook_craft_value_not_mapped@/transforms/0', self::failure( 'value.map', DataValue::string( '1' ), $options ), '"1" is not 1.' );
		self::assertSame( 'webhook_craft_value_not_mapped@/transforms/0', self::failure( 'value.map', DataValue::string( 'COD' ), $options ) );

		self::assertSame( '"COD"', self::json( self::run_transform( 'value.map', DataValue::string( 'COD' ), '{"pairs":[{"from":"cod","to":"Cash"}],"unmatched":"keep"}' ) ) );
		self::assertSame( 'null', self::json( self::run_transform( 'value.map', DataValue::string( 'COD' ), '{"pairs":[{"from":"cod","to":"Cash"}],"unmatched":"null"}' ) ) );

		self::assertSame( 'webhook_craft_duplicate_mapping@/transforms/0/options', self::failure( 'value.map', DataValue::string( 'x' ), '{"pairs":[{"from":"a","to":1},{"from":"a","to":2}]}' ) );
		self::assertSame( '"two"', self::json( self::run_transform( 'value.map', DataValue::string( 'a' ), '{"pairs":[{"from":1,"to":"one"},{"from":"a","to":"two"}]}' ) ), '1 and "1" style keys are distinct.' );
		self::assertSame( 'webhook_craft_invalid_transform_options@/transforms/0/options', self::failure( 'value.map', DataValue::string( 'x' ), '{"pairs":[{"from":[],"to":1}]}' ) );

		$too_many = '{"pairs":[' . implode( ',', array_map( static fn ( int $i ): string => '{"from":' . $i . ',"to":' . $i . '}', range( 1, 101 ) ) ) . ']}';
		self::assertStringStartsWith( 'webhook_craft_option_', self::failure( 'value.map', DataValue::integer( 1 ), $too_many ) );
	}

	/**
	 * Type conversion cases.
	 *
	 * @return iterable<string, array{0: string, 1: DataValue, 2: string}>
	 */
	public static function conversions(): iterable {
		yield 'string from integer' => array( 'type.string', DataValue::integer( 2 ), '"2"' );
		yield 'string from boolean' => array( 'type.string', DataValue::boolean( true ), '"true"' );
		yield 'string from decimal keeps scale' => array( 'type.string', DataValue::decimal( '849.00' ), '"849.00"' );
		yield 'string from datetime' => array( 'type.string', DataValue::datetime( '2026-12-16T11:30:00+05:30' ), '"2026-12-16T11:30:00+05:30"' );
		yield 'integer from text' => array( 'type.integer', DataValue::string( '42' ), '42' );
		yield 'integer from negative text' => array( 'type.integer', DataValue::string( '-7' ), '-7' );
		yield 'integer from whole decimal' => array( 'type.integer', DataValue::decimal( '42' ), '42' );
		yield 'integer at the limit' => array( 'type.integer', DataValue::string( (string) PHP_INT_MAX ), (string) PHP_INT_MAX );
		yield 'decimal from text' => array( 'type.decimal', DataValue::string( '500.00' ), '"500.00"' );
		yield 'decimal from integer' => array( 'type.decimal', DataValue::integer( -3 ), '"-3"' );
		yield 'boolean from text' => array( 'type.boolean', DataValue::string( 'false' ), 'false' );
		yield 'boolean unchanged' => array( 'type.boolean', DataValue::boolean( true ), 'true' );
	}

	/**
	 * Converts exactly.
	 *
	 * @param string    $id       Transformer.
	 * @param DataValue $input    Input.
	 * @param string    $expected Expected JSON.
	 */
	#[DataProvider( 'conversions' )]
	public function test_type_conversions( string $id, DataValue $input, string $expected ): void {
		self::assertSame( $expected, self::json( self::run_transform( $id, $input ) ) );
	}

	/**
	 * Rejected conversions.
	 *
	 * @return iterable<string, array{0: string, 1: DataValue, 2: string}>
	 */
	public static function rejected_conversions(): iterable {
		yield 'integer no truncation' => array( 'type.integer', DataValue::string( '4.0' ), 'webhook_craft_invalid_integer' );
		yield 'integer no fractional decimal' => array( 'type.integer', DataValue::decimal( '4.0' ), 'webhook_craft_invalid_integer' );
		yield 'integer whitespace' => array( 'type.integer', DataValue::string( ' 4' ), 'webhook_craft_invalid_integer' );
		yield 'integer plus' => array( 'type.integer', DataValue::string( '+4' ), 'webhook_craft_invalid_integer' );
		yield 'integer leading zero' => array( 'type.integer', DataValue::string( '04' ), 'webhook_craft_invalid_integer' );
		yield 'integer overflow' => array( 'type.integer', DataValue::string( '9223372036854775808' ), 'webhook_craft_integer_overflow' );
		yield 'integer null' => array( 'type.integer', DataValue::null(), 'webhook_craft_transform_type_mismatch' );
		yield 'decimal exponent' => array( 'type.decimal', DataValue::string( '1e3' ), 'webhook_craft_invalid_decimal' );
		yield 'decimal comma' => array( 'type.decimal', DataValue::string( '1,5' ), 'webhook_craft_invalid_decimal' );
		yield 'decimal negative zero' => array( 'type.decimal', DataValue::string( '-0.00' ), 'webhook_craft_invalid_decimal' );
		yield 'boolean truthiness' => array( 'type.boolean', DataValue::string( '1' ), 'webhook_craft_invalid_boolean' );
		yield 'boolean case' => array( 'type.boolean', DataValue::string( 'True' ), 'webhook_craft_invalid_boolean' );
		yield 'boolean from integer' => array( 'type.boolean', DataValue::integer( 1 ), 'webhook_craft_transform_type_mismatch' );
		yield 'string from null' => array( 'type.string', DataValue::null(), 'webhook_craft_transform_type_mismatch' );
		yield 'string from list' => array( 'type.string', DataValue::list_of( array() ), 'webhook_craft_transform_type_mismatch' );
	}

	/**
	 * Rejects inexact conversions.
	 *
	 * @param string    $id    Transformer.
	 * @param DataValue $input Input.
	 * @param string    $code  Expected code.
	 */
	#[DataProvider( 'rejected_conversions' )]
	public function test_type_conversions_never_coerce( string $id, DataValue $input, string $code ): void {
		self::assertSame( $code . '@/transforms/0', self::failure( $id, $input ) );
	}

	public function test_number_round(): void {
		self::assertSame( '"849.01"', self::json( self::run_transform( 'number.round', DataValue::decimal( '849.005' ), '{"scale":2}' ) ) );
		self::assertSame( '"849.00"', self::json( self::run_transform( 'number.round', DataValue::decimal( '849.005' ), '{"scale":2,"mode":"half_even"}' ) ) );
		self::assertSame( '"12.000"', self::json( self::run_transform( 'number.round', DataValue::integer( 12 ), '{"scale":3}' ) ) );
		self::assertStringStartsWith( 'webhook_craft_option_', self::failure( 'number.round', DataValue::decimal( '1' ), '{"scale":11}' ) );
		self::assertStringStartsWith( 'webhook_craft_option_', self::failure( 'number.round', DataValue::decimal( '1' ), '{"scale":2,"mode":"ceil"}' ) );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/transforms/0', self::failure( 'number.round', DataValue::string( '1.5' ), '{"scale":0}' ) );
	}

	public function test_number_to_json_number_keeps_exact_digits(): void {
		$value = self::run_transform( 'number.to_json_number', DataValue::decimal( '849.00' ) );

		self::assertSame( ValueType::JSON_NUMBER, $value->type() );
		self::assertSame( '849.00', JsonSerializer::for_payloads()->serialize( $value ) );
		self::assertSame( '-12', self::json( self::run_transform( 'number.to_json_number', DataValue::integer( -12 ) ) ) );
		self::assertSame( '123456789012345678901234567890.000000001', self::json( self::run_transform( 'number.to_json_number', DataValue::decimal( '123456789012345678901234567890.000000001' ) ) ) );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/transforms/0', self::failure( 'number.to_json_number', DataValue::string( '1' ) ) );
	}

	public function test_collection_transforms(): void {
		$items = DataValue::list_of( array( DataValue::string( 'A' ), DataValue::integer( 2 ), DataValue::decimal( '3.50' ), DataValue::boolean( false ) ) );

		self::assertSame( "\"A\\n2\\n3.50\\nfalse\"", self::json( self::run_transform( 'collection.join', $items, '{"separator":"\n"}' ) ) );
		self::assertSame( '"A23.50false"', self::json( self::run_transform( 'collection.join', $items ) ) );
		self::assertSame( '""', self::json( self::run_transform( 'collection.join', DataValue::list_of( array() ) ) ) );
		self::assertSame( 'webhook_craft_collection_item_not_scalar@/transforms/0', self::failure( 'collection.join', DataValue::list_of( array( DataValue::null() ) ) ) );
		self::assertSame( 'webhook_craft_collection_item_not_scalar@/transforms/0', self::failure( 'collection.join', DataValue::list_of( array( DataValue::list_of( array() ) ) ) ) );

		self::assertSame( '4', self::json( self::run_transform( 'collection.count', $items ) ) );
		self::assertSame( '0', self::json( self::run_transform( 'collection.count', DataValue::list_of( array() ) ) ) );
		self::assertSame( '"A"', self::json( self::run_transform( 'collection.first', $items ) ) );
		self::assertSame( 'false', self::json( self::run_transform( 'collection.last', $items ) ) );
		self::assertSame( 'missing', self::json( self::run_transform( 'collection.first', DataValue::list_of( array() ) ) ), 'Empty list returns missing.' );
		self::assertSame( 'missing', self::json( self::run_transform( 'collection.last', DataValue::list_of( array() ) ) ) );
		self::assertSame( 'webhook_craft_transform_type_mismatch@/transforms/0', self::failure( 'collection.count', DataValue::object_of( array() ) ) );

		$huge = DataValue::list_of( array_fill( 0, 3, DataValue::string( str_repeat( 'x', 200000 ) ) ) );
		self::assertSame( 'webhook_craft_value_too_large@/transforms/0', self::failure( 'collection.join', $huge ) );
	}

	public function test_missing_input_skips_steps_that_do_not_accept_it(): void {
		foreach ( CoreTransformers::all() as $transformer ) {
			$definition = $transformer->definition();
			if ( $definition->accepts_missing() ) {
				continue;
			}

			$options = array(
				'text.replace'       => '{"search":"a","replace":"b"}',
				'text.truncate'      => '{"max_characters":1}',
				'value.map'          => '{"pairs":[{"from":1,"to":2}]}',
				'number.round'       => '{"scale":0}',
				'text.split'         => '{"delimiter":","}',
				'number.multiply'    => '{"factor":"2","scale":0}',
				'number.divide'      => '{"divisor":"2","scale":0}',
				'number.minor_units' => '{"currency":"INR"}',
				'number.format'      => '{"decimals":2}',
				'currency.format'    => '{"currency":"INR","symbol":"₹"}',
				'date.format'        => '{"format":"Y"}',
				'date.add'           => '{"amount":1,"unit":"days"}',
			);

			self::assertTrue( self::run_transform( $definition->id(), DataValue::missing(), $options[ $definition->id() ] ?? '{}' )->is_missing(), $definition->id() );
		}
	}

	public function test_definitions_are_consistent(): void {
		foreach ( CoreTransformers::all() as $transformer ) {
			$definition = $transformer->definition();
			self::assertNotContains( ValueType::JSON_NUMBER, $definition->accepted_types(), $definition->id() );
			self::assertSame( 'number.to_json_number' === $definition->id(), in_array( ValueType::JSON_NUMBER, $definition->output_types(), true ), $definition->id() );
			self::assertSame( in_array( $definition->id(), array( 'collection.first', 'collection.last' ), true ), $definition->returns_missing(), $definition->id() );
			self::assertSame( 'text.default' === $definition->id(), $definition->accepts_missing(), $definition->id() );
			self::assertLessThanOrEqual( FlowSchema::MAX_OPTION_PROPERTIES, count( $definition->options_schema()['properties'] ?? array() ) );
		}
	}

	public function test_every_core_transformer_has_an_example_that_holds(): void {
		foreach ( CoreTransformers::all() as $transformer ) {
			$definition = $transformer->definition();
			$examples   = $definition->to_array()['examples'];
			self::assertIsArray( $examples );
			self::assertNotSame( array(), $examples, $definition->id() . ' needs a catalog example.' );

			foreach ( $examples as $example ) {
				self::assertIsArray( $example );
				$options  = json_encode( (object) ( $example['options'] ?? array() ), JSON_UNESCAPED_UNICODE );
				$expected = self::example_value( $example['output'], $example['output_type'] ?? null );
				$actual   = self::run_transform( $definition->id(), self::example_value( $example['input'], $example['input_type'] ?? null ), false === $options ? '{}' : $options );

				self::assertSame( $expected->type(), $actual->type(), $definition->id() );
				self::assertSame( self::json( $expected ), self::json( $actual ), $definition->id() );
			}
		}
	}

	public function test_text_trim_is_linear_on_long_internal_whitespace(): void {
		$inner = str_repeat( ' ', 200000 );
		$text  = self::run_transform( 'text.trim', DataValue::string( "\u{3000} a" . $inner . "b \u{2029}" ) );

		self::assertSame( 'a' . $inner . 'b', $text->raw(), 'A quadratic scan would not finish in the suite time.' );
		self::assertSame( '""', self::json( self::run_transform( 'text.trim', DataValue::string( str_repeat( "\u{2003}", 100000 ) ) ) ) );
		self::assertSame( 'webhook_craft_invalid_utf8@/transforms/0', self::failure( 'text.trim', DataValue::string( " a\xC3 " ) ) );
	}

	public function test_text_results_are_valid_utf8_and_bounded(): void {
		$limit = FlowSchema::MAX_BODY_BYTES;

		self::assertSame( str_repeat( 'x', $limit ), self::run_transform( 'text.trim', DataValue::string( str_repeat( 'x', $limit ) ) )->raw(), 'The limit itself is allowed.' );
		self::assertSame( 'webhook_craft_value_too_large@/transforms/0', self::failure( 'text.trim', DataValue::string( str_repeat( 'x', $limit + 1 ) ) ) );
		self::assertSame( 'webhook_craft_value_too_large@/transforms/0', self::failure( 'type.string', DataValue::string( str_repeat( 'x', $limit + 1 ) ) ) );
		self::assertSame( 'webhook_craft_value_too_large@/transforms/0', self::failure( 'text.upper', DataValue::string( str_repeat( "\u{0390}", intdiv( $limit, 2 ) ) ) ), 'Expansion (2 to 6 bytes) is bounded.' );

		foreach ( array( 'type.string', 'text.upper', 'text.lower', 'text.trim' ) as $id ) {
			self::assertSame( 'webhook_craft_invalid_utf8@/transforms/0', self::failure( $id, DataValue::string( "Jodhpur\xFF" ) ), $id );
		}
	}
}
