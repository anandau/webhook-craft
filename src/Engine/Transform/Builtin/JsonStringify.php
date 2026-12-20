<?php
/**
 * Transformer json.stringify.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;

/**
 * `json.stringify`: the JSON text of any value, written exactly as the payload would be:
 * decimals as strings, `{}` and `[]` kept, object members in order. For a destination that
 * expects JSON inside a string field.
 */
final class JsonStringify extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'json.stringify',
			'JSON text',
			'Writes a value as JSON text.',
			'text',
			array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL, ValueType::BOOLEAN, ValueType::DATETIME, ValueType::NULL, ValueType::OBJECT, ValueType::LIST ),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'   => array( 'A', 'B' ),
					'options' => array(),
					'output'  => '["A","B"]',
				),
			)
		);
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the value cannot be written as JSON, or is too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		// The serializer's own failures (too deep, too large, invalid text) keep their stable
		// codes through the pipeline.
		return self::string_result( JsonSerializer::for_payloads()->serialize( $input ) );
	}
}
