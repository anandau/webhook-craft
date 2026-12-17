<?php
/**
 * Transformer number.to_json_number.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;

/**
 * `number.to_json_number` (ADR-0010): marks a decimal or integer to be written as a bare JSON
 * number token with its exact digits (`849.00`). Output-only: the validator allows it only as
 * the last step of a payload node. Receivers that parse JSON numbers as doubles may round.
 */
final class NumberToJsonNumber extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.to_json_number',
			'Write as JSON number',
			'Writes a decimal or integer as an exact JSON number in the payload.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::JSON_NUMBER ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'       => '849.50',
					'input_type'  => 'decimal',
					'output'      => '849.50',
					'output_type' => 'json_number',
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
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$raw = $input->raw();

		return DataValue::json_number( is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : '' ) );
	}
}
