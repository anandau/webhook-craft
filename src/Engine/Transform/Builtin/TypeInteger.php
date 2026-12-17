<?php
/**
 * Transformer type.integer.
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
 * `type.integer`: converts canonical integer text or a decimal without a fractional part.
 * Nothing is truncated or rounded: `"4.0"` and decimal `4.0` are errors, as are whitespace,
 * `+`, leading zeros and values beyond the platform integer range.
 */
final class TypeInteger extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'type.integer',
			'Convert to integer',
			'Converts text or a whole decimal to an integer.',
			'type',
			array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL ),
			array( ValueType::INTEGER ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => '4',
					'output' => 4,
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
	 * @throws TransformException When the value is not an exact integer.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$raw = $input->raw();
		if ( is_int( $raw ) ) {
			return $input;
		}

		if ( ! is_string( $raw ) || ( ValueType::DECIMAL === $input->type() && str_contains( $raw, '.' ) ) ) {
			throw new TransformException( 'webhook_craft_invalid_integer' );
		}

		try {
			return DataValue::integer_from_string( $raw );
		} catch ( InvalidArgumentException $e ) {
			throw new TransformException( 'webhook_craft_integer_overflow' === $e->getMessage() ? 'webhook_craft_integer_overflow' : 'webhook_craft_invalid_integer' );
		}
	}
}
