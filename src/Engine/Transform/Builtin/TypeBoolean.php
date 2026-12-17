<?php
/**
 * Transformer type.boolean.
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

/**
 * `type.boolean`: converts exactly `"true"` or `"false"`. No other text, number or PHP
 * truthiness is accepted.
 */
final class TypeBoolean extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'type.boolean',
			'Convert to boolean',
			'Converts the text "true" or "false" to a boolean.',
			'type',
			array( ValueType::STRING, ValueType::BOOLEAN ),
			array( ValueType::BOOLEAN ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => 'true',
					'output' => true,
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
	 * @throws TransformException When the text is not "true" or "false".
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$raw = $input->raw();
		if ( is_bool( $raw ) ) {
			return $input;
		}

		if ( 'true' === $raw || 'false' === $raw ) {
			return DataValue::boolean( 'true' === $raw );
		}

		throw new TransformException( 'webhook_craft_invalid_boolean' );
	}
}
