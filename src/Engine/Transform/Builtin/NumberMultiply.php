<?php
/**
 * Transformer number.multiply.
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
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * `number.multiply`: multiplies by the decimal `factor` (written as text, such as "0.18")
 * exactly, then rounds to `scale` places with `mode` (default half_up). Operands longer than
 * 60 digits are refused (`webhook_craft_number_overflow`).
 */
final class NumberMultiply extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.multiply',
			'Multiply',
			'Multiplies a number by a fixed factor, exactly.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::DECIMAL ),
			array(
				'type'       => 'object',
				'properties' => array(
					'factor' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 62,
					),
					'scale'  => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 10,
					),
					'mode'   => array(
						'type'    => 'string',
						'enum'    => DecimalMath::MODES,
						'default' => DecimalMath::HALF_UP,
					),
				),
				'required'   => array( 'factor', 'scale' ),
			),
			false,
			array(
				array(
					'input'       => '849.00',
					'input_type'  => 'decimal',
					'options'     => array(
						'factor' => '0.18',
						'scale'  => 2,
					),
					'output'      => '152.82',
					'output_type' => 'decimal',
				),
			)
		);
	}

	/**
	 * Checks the factor before anything runs.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When the factor is not a canonical decimal.
	 */
	public function validate_options( array $options ): void {
		self::decimal_option( $options, 'factor' );
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When an operand is too long or the options are invalid.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$scale = self::integer_option( $options, 'scale', 0 );
		$mode  = self::string_option( $options, 'mode', DecimalMath::HALF_UP );

		return DataValue::decimal( DecimalMath::round( DecimalMath::multiply( self::number_text( $input ), self::decimal_option( $options, 'factor' ) ), $scale, $mode ) );
	}
}
