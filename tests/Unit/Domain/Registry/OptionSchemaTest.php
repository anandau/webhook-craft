<?php
/**
 * Option schema subset tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OptionSchema;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;

/**
 * Covers ADR-0012: the closed option-schema subset.
 */
final class OptionSchemaTest extends TestCase {

	private const PHONE = array(
		'type'       => 'object',
		'properties' => array(
			'region'   => array(
				'type'      => 'string',
				'minLength' => 2,
				'maxLength' => 2,
			),
			'format'   => array(
				'type' => 'string',
				'enum' => array( 'E164', 'digits' ),
			),
			'scale'    => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 10,
			),
			'list'     => array(
				'type'     => 'array',
				'maxItems' => 2,
				'items'    => array( 'type' => 'string' ),
			),
			'anything' => array(),
		),
		'required'   => array( 'region' ),
	);

	/**
	 * Validates JSON options against the phone schema.
	 *
	 * @param string $json Options JSON.
	 * @return list<string> Codes and pointers.
	 */
	private function errors( string $json ): array {
		$errors = OptionSchema::validate( self::PHONE, StrictJsonDecoder::for_configuration()->decode( $json ), Path::root()->with( 'options' ) );

		return array_map( static fn ( $error ): string => $error->code . '@' . $error->pointer, $errors );
	}

	public function test_accepts_valid_options(): void {
		OptionSchema::assert_supported( self::PHONE );

		self::assertSame( array(), $this->errors( '{"region":"IN","format":"E164","scale":0,"list":["a"],"anything":{"x":[1]}}' ) );
		self::assertSame( array(), $this->errors( '{"region":"IN"}' ) );
	}

	/**
	 * Invalid option documents.
	 *
	 * @return iterable<string, array{string, list<string>}>
	 */
	public static function invalid_options(): iterable {
		yield 'required missing' => array( '{}', array( 'webhook_craft_option_required@/options/region' ) );
		yield 'unknown member (closed by default)' => array( '{"region":"IN","extra":1}', array( 'webhook_craft_option_unknown@/options/extra' ) );
		yield 'wrong type' => array( '{"region":91}', array( 'webhook_craft_option_invalid_type@/options/region' ) );
		yield 'too short' => array( '{"region":"I"}', array( 'webhook_craft_option_out_of_range@/options/region' ) );
		yield 'counts code points' => array( '{"region":"ÉÉÉ"}', array( 'webhook_craft_option_out_of_range@/options/region' ) );
		yield 'not in enum' => array( '{"region":"IN","format":"e164"}', array( 'webhook_craft_option_not_allowed@/options/format' ) );
		yield 'below minimum' => array( '{"region":"IN","scale":-1}', array( 'webhook_craft_option_out_of_range@/options/scale' ) );
		yield 'above maximum' => array( '{"region":"IN","scale":11}', array( 'webhook_craft_option_out_of_range@/options/scale' ) );
		yield 'too many items' => array( '{"region":"IN","list":["a","b","c"]}', array( 'webhook_craft_option_out_of_range@/options/list' ) );
		yield 'bad item' => array( '{"region":"IN","list":[true]}', array( 'webhook_craft_option_invalid_type@/options/list/0' ) );
		yield 'null is not a string' => array( '{"region":null}', array( 'webhook_craft_option_invalid_type@/options/region' ) );
	}

	/**
	 * Covers invalid options.
	 *
	 * @param string $json     Options JSON.
	 * @param array  $expected Expected code@pointer list.
	 *
	 * @phpstan-param list<string> $expected
	 */
	#[DataProvider( 'invalid_options' )]
	public function test_rejects_invalid_options( string $json, array $expected ): void {
		self::assertSame( $expected, $this->errors( $json ) );
	}

	public function test_enum_comparison_is_type_strict(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array( 'v' => array( 'enum' => array( 1, 'true', null ) ) ),
		);

		$codes = static function ( string $json ) use ( $schema ): int {
			return count( OptionSchema::validate( $schema, StrictJsonDecoder::for_configuration()->decode( $json ), Path::root() ) );
		};

		self::assertSame( 0, $codes( '{"v":1}' ) );
		self::assertSame( 0, $codes( '{"v":null}' ) );
		self::assertSame( 1, $codes( '{"v":"1"}' ) );
		self::assertSame( 1, $codes( '{"v":true}' ) );
	}

	public function test_additional_properties_true_opens_an_object(): void {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => true,
		);

		self::assertSame( array(), OptionSchema::validate( $schema, DataValue::object_of( array( 'x' => DataValue::integer( 1 ) ) ), Path::root() ) );
	}

	public function test_default_schema_allows_no_options(): void {
		$schema = array( 'type' => 'object' );

		self::assertSame( array(), OptionSchema::validate( $schema, DataValue::object_of( array() ), Path::root() ) );
		self::assertCount( 1, OptionSchema::validate( $schema, DataValue::object_of( array( 'x' => DataValue::null() ) ), Path::root() ) );
	}

	/**
	 * Unsupported schemas.
	 *
	 * @return iterable<string, array{array<int|string, mixed>}>
	 */
	public static function unsupported_schemas(): iterable {
		yield 'root not object' => array( array( 'type' => 'string' ) );
		yield 'no type at root' => array( array() );
		yield 'unknown keyword' => array(
			array(
				'type'    => 'object',
				'pattern' => 'x',
			),
		);
		yield 'unknown type' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array( 'type' => 'number' ) ),
			),
		);
		yield 'string keyword on integer' => array(
			array(
				'type'       => 'object',
				'properties' => array(
					'a' => array(
						'type'      => 'integer',
						'maxLength' => 2,
					),
				),
			),
		);
		yield 'required not declared' => array(
			array(
				'type'     => 'object',
				'required' => array( 'a' ),
			),
		);
		yield 'non-simple property name' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'Bad-Name' => array() ),
			),
		);
		yield 'empty enum' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array( 'enum' => array() ) ),
			),
		);
		yield 'object enum entry' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array( 'enum' => array( array( 'x' ) ) ) ),
			),
		);
		yield 'non-boolean additionalProperties' => array(
			array(
				'type'                 => 'object',
				'additionalProperties' => array(),
			),
		);
		yield 'non-integer bound' => array(
			array(
				'type'       => 'object',
				'properties' => array(
					'a' => array(
						'type'    => 'integer',
						'minimum' => 1.5,
					),
				),
			),
		);
	}

	/**
	 * Malformed declarations: each property schema is placed under a valid object root.
	 *
	 * @return iterable<string, array{array<int|string, mixed>}>
	 */
	public static function malformed_property_schemas(): iterable {
		yield 'null type' => array( array( 'type' => null ) );
		yield 'type list' => array( array( 'type' => array( 'string', 'null' ) ) );
		yield 'null minLength' => array(
			array(
				'type'      => 'string',
				'minLength' => null,
			),
		);
		yield 'string maxLength' => array(
			array(
				'type'      => 'string',
				'maxLength' => '10',
			),
		);
		yield 'negative minLength' => array(
			array(
				'type'      => 'string',
				'minLength' => -1,
			),
		);
		yield 'negative maxItems' => array(
			array(
				'type'     => 'array',
				'maxItems' => -1,
			),
		);
		yield 'minLength above maxLength' => array(
			array(
				'type'      => 'string',
				'minLength' => 5,
				'maxLength' => 2,
			),
		);
		yield 'minimum above maximum' => array(
			array(
				'type'    => 'integer',
				'minimum' => 10,
				'maximum' => 1,
			),
		);
		yield 'minItems above maxItems' => array(
			array(
				'type'     => 'array',
				'minItems' => 3,
				'maxItems' => 2,
			),
		);
		yield 'null additionalProperties' => array(
			array(
				'type'                 => 'object',
				'additionalProperties' => null,
			),
		);
		yield 'null properties' => array(
			array(
				'type'       => 'object',
				'properties' => null,
			),
		);
		yield 'list-shaped properties' => array(
			array(
				'type'       => 'object',
				'properties' => array( array( 'type' => 'string' ) ),
			),
		);
		yield 'invalid nested property schema' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'inner' => array( 'type' => 'decimal' ) ),
			),
		);
		yield 'nested property schema not a map' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'inner' => 'string' ),
			),
		);
		yield 'invalid items schema' => array(
			array(
				'type'  => 'array',
				'items' => array( 'maxLength' => 2 ),
			),
		);
		yield 'required not a list' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array() ),
				'required'   => array( 'x' => 'a' ),
			),
		);
		yield 'required duplicates' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array() ),
				'required'   => array( 'a', 'a' ),
			),
		);
		yield 'required non-string' => array(
			array(
				'type'       => 'object',
				'properties' => array( 'a' => array() ),
				'required'   => array( 1 ),
			),
		);
		yield 'null enum' => array( array( 'enum' => null ) );
		yield 'duplicate enum entries' => array( array( 'enum' => array( 'a', 'a' ) ) );
		yield 'enum entry violating its type' => array(
			array(
				'type' => 'string',
				'enum' => array( 'a', 1 ),
			),
		);
		yield 'enum entry violating its bounds' => array(
			array(
				'type'      => 'string',
				'maxLength' => 2,
				'enum'      => array( 'ab', 'abc' ),
			),
		);
		yield 'float enum entry' => array( array( 'enum' => array( 1.5 ) ) );
		yield 'default of the wrong type' => array(
			array(
				'type'    => 'integer',
				'default' => '5',
			),
		);
		yield 'default out of range' => array(
			array(
				'type'    => 'integer',
				'maximum' => 10,
				'default' => 11,
			),
		);
		yield 'default not in enum' => array(
			array(
				'type'    => 'string',
				'enum'    => array( 'E164', 'digits' ),
				'default' => 'e164',
			),
		);
		yield 'float default' => array( array( 'default' => 0.5 ) );
		yield 'null description' => array( array( 'description' => null ) );
		yield 'unknown nested keyword' => array( array( 'format' => 'email' ) );
	}

	/**
	 * Covers malformed property declarations.
	 *
	 * @param array<int|string, mixed> $property Property schema.
	 */
	#[DataProvider( 'malformed_property_schemas' )]
	public function test_rejects_malformed_property_declarations( array $property ): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_unsupported_option_schema' ) );
		OptionSchema::assert_supported(
			array(
				'type'       => 'object',
				'properties' => array( 'option' => $property ),
			)
		);
	}

	public function test_accepts_valid_declarations_with_defaults_and_enums(): void {
		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'description'          => 'Phone options.',
			'properties'           => array(
				'region'    => array(
					'type'      => 'string',
					'minLength' => 2,
					'maxLength' => 2,
					'default'   => 'IN',
				),
				'format'    => array(
					'type'    => 'string',
					'enum'    => array( 'E164', 'digits' ),
					'default' => 'E164',
				),
				'mode'      => array( 'enum' => array( null, 1, 'one', true ) ),
				'scale'     => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 0,
					'default' => 0,
				),
				'tags'      => array(
					'type'     => 'array',
					'minItems' => 0,
					'maxItems' => 3,
					'items'    => array( 'type' => 'string' ),
					'default'  => array( 'a' ),
				),
				'value'     => array( 'default' => array( 'nested' => array( 1, null ) ) ),
				'empty_any' => array(),
			),
			'required'             => array( 'region' ),
		);

		OptionSchema::assert_supported( $schema );
		self::assertSame( array(), OptionSchema::validate( $schema, StrictJsonDecoder::for_configuration()->decode( '{"region":"IN","mode":"one","tags":[]}' ), Path::root() ) );
	}

	/**
	 * Covers unsupported schemas.
	 *
	 * @param array<int|string, mixed> $schema Schema.
	 */
	#[DataProvider( 'unsupported_schemas' )]
	public function test_rejects_unsupported_schemas( array $schema ): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_unsupported_option_schema' ) );
		OptionSchema::assert_supported( $schema );
	}

	public function test_definitions_reject_unsupported_option_schemas(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_unsupported_option_schema' ) );
		$schema = array(
			'type'              => 'object',
			'patternProperties' => array(),
		);
		new TransformerDefinition( 'text.trim', 'Trim', '', 'text', array( ValueType::STRING ), array( ValueType::STRING ), $schema );
	}

	public function test_trigger_definitions_expose_their_options_schema(): void {
		$trigger = new TriggerDefinition( 'wp.post.published', 'Post published', '', 'wordpress', array( 'post' ) );

		self::assertSame( array( 'type' => 'object' ), $trigger->options_schema() );
	}
}
