<?php
/**
 * Transformer type.decimal.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;

/**
 * `type.decimal`: converts canonical decimal text (`"500.00"`) or an integer to a decimal,
 * keeping the scale. Whitespace, `+`, exponents, leading zeros and negative zero are errors.
 */
final class TypeDecimal extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'type.decimal',
			'Convert to decimal',
			'Converts text or an integer to an exact decimal.',
			'type',
			array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL ),
			array( ValueType::DECIMAL ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'       => '849.50',
					'output'      => '849.50',
					'output_type' => 'decimal',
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
	 * @throws TransformException When the text is not a canonical decimal.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$raw = $input->raw();
		if ( ValueType::DECIMAL === $input->type() ) {
			return $input;
		}

		$text = is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : '' );

		try {
			return DataValue::decimal( $text );
		} catch ( InvalidArgumentException ) {
			throw new TransformException( 'webhook_craft_invalid_decimal' );
		}
	}
}
