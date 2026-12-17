<?php
/**
 * Transformer number.round.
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
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * `number.round`: rounds to exactly `scale` fractional digits with exact string arithmetic
 * (DecimalMath). Modes: `half_up` (default), `half_even`, `down`, `up`.
 */
final class NumberRound extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.round',
			'Round number',
			'Rounds a number to a fixed number of decimal places.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::DECIMAL ),
			array(
				'type'       => 'object',
				'properties' => array(
					'scale' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 10,
					),
					'mode'  => array(
						'type'    => 'string',
						'enum'    => DecimalMath::MODES,
						'default' => DecimalMath::HALF_UP,
					),
				),
				'required'   => array( 'scale' ),
			),
			false,
			array(
				array(
					'input'       => '849.005',
					'input_type'  => 'decimal',
					'options'     => array( 'scale' => 2 ),
					'output'      => '849.01',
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
	 * @throws TransformException When the options are invalid.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$raw  = $input->raw();
		$text = is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : '' );

		try {
			return DataValue::decimal( DecimalMath::round( $text, self::integer_option( $options, 'scale', 0 ), self::string_option( $options, 'mode', DecimalMath::HALF_UP ) ) );
		} catch ( InvalidArgumentException ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}
	}
}
