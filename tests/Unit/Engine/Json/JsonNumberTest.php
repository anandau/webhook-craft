<?php
/**
 * Output-only JSON number tests (ADR-0010).
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Json;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Engine\Json\JsonEncodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;

/**
 * Covers the `json_number` value: exact digits on the wire, payload serializer only, and never
 * a field, transformer input or operator operand type.
 */
final class JsonNumberTest extends TestCase {

	public function test_payloads_write_the_exact_digits(): void {
		$payload = DataValue::object_of(
			array(
				'amount'   => DataValue::json_number( '849.00' ),
				'negative' => DataValue::json_number( '-0.50' ),
				'large'    => DataValue::json_number( '123456789012345678901234567890.123456789' ),
				'integer'  => DataValue::json_number( '9007199254740993' ),
				'zero'     => DataValue::json_number( '0.000' ),
				'string'   => DataValue::decimal( '849.00' ),
				'list'     => DataValue::list_of( array( DataValue::json_number( '1.10' ) ) ),
			)
		);

		self::assertSame(
			'{"amount":849.00,"negative":-0.50,"large":123456789012345678901234567890.123456789,"integer":9007199254740993,"zero":0.000,"string":"849.00","list":[1.10]}',
			JsonSerializer::for_payloads()->serialize( $payload ),
			'Scale kept, no exponent, no rounding; decimals stay strings by default.'
		);
	}

	public function test_only_canonical_text_is_accepted(): void {
		foreach ( array( '-0', '-0.00', '1e3', '01', '1.', '.5', '+1', ' 1', 'NaN', 'Infinity', '' ) as $text ) {
			try {
				DataValue::json_number( $text );
				self::fail( 'Accepted ' . $text );
			} catch ( InvalidArgumentException $e ) {
				self::assertSame( 'webhook_craft_invalid_json_number', $e->getMessage() );
			}
		}
	}

	public function test_configuration_json_never_contains_json_numbers(): void {
		try {
			JsonSerializer::for_configuration()->serialize( DataValue::list_of( array( DataValue::json_number( '1.5' ) ) ) );
			self::fail( 'Configuration serializer wrote a JSON number.' );
		} catch ( JsonEncodeException $e ) {
			self::assertSame( 'webhook_craft_json_number_not_allowed', $e->getMessage() );
		}
	}

	public function test_json_number_is_output_only_in_definitions(): void {
		self::assertNotContains( ValueType::JSON_NUMBER, ValueType::data_types() );
		self::assertCount( count( ValueType::cases() ) - 1, ValueType::data_types() );

		$attempts = array(
			'field'             => static fn () => new FieldDefinition( 'order.amount', 'Amount', ValueType::JSON_NUMBER, false, Sensitivity::STANDARD ),
			'list element'      => static fn () => new FieldDefinition( 'order.amounts', 'Amounts', ValueType::LIST, false, Sensitivity::STANDARD, '', null, ValueType::JSON_NUMBER ),
			'transformer input' => static fn () => new TransformerDefinition( 'test.in', 'In', '', 'test', array( ValueType::JSON_NUMBER ), array( ValueType::STRING ) ),
			'operator left'     => static fn () => new OperatorDefinition( 'test_left', 'Left', array( ValueType::JSON_NUMBER ), OperandRelation::NONE ),
			'operator right'    => static fn () => new OperatorDefinition( 'test_right', 'Right', array( ValueType::STRING ), OperandRelation::INDEPENDENT, array( ValueType::JSON_NUMBER ) ),
		);

		foreach ( $attempts as $name => $attempt ) {
			try {
				$attempt();
				self::fail( $name . ' accepted json_number.' );
			} catch ( RegistryException $e ) {
				self::assertSame( 'webhook_craft_json_number_output_only', $e->getMessage(), $name );
			}
		}

		$output = new TransformerDefinition( 'test.out', 'Out', '', 'test', array( ValueType::DECIMAL ), array( ValueType::JSON_NUMBER ) );
		self::assertSame( array( 'json_number' ), $output->to_array()['output_types'] );
	}
}
