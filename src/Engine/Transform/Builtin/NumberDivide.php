<?php
/**
 * Transformer number.divide.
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
 * `number.divide`: divides by the decimal `divisor` (written as text, not zero) and rounds the
 * exact quotient to `scale` places with `mode` (default half_up). A zero divisor is refused
 * when the flow is published. Operands longer than 60 digits are refused.
 */
final class NumberDivide extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.divide',
			'Divide',
			'Divides a number by a fixed divisor, exactly.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::DECIMAL ),
			array(
				'type'       => 'object',
				'properties' => array(
					'divisor' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 62,
					),
					'scale'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 10,
					),
					'mode'    => array(
						'type'    => 'string',
						'enum'    => DecimalMath::MODES,
						'default' => DecimalMath::HALF_UP,
					),
				),
				'required'   => array( 'divisor', 'scale' ),
			),
			false,
			array(
				array(
					'input'       => '849.00',
					'input_type'  => 'decimal',
					'options'     => array(
						'divisor' => '3',
						'scale'   => 2,
					),
					'output'      => '283.00',
					'output_type' => 'decimal',
				),
			)
		);
	}

	/**
	 * Checks the divisor before anything runs.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When the divisor is not a canonical decimal, or is zero.
	 */
	public function validate_options( array $options ): void {
		$divisor = self::decimal_option( $options, 'divisor' );
		if ( 0 === DecimalMath::compare( $divisor, '0' ) ) {
			throw new TransformException( 'webhook_craft_division_by_zero' );
		}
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

		return DataValue::decimal( DecimalMath::divide( self::number_text( $input ), self::decimal_option( $options, 'divisor' ), $scale, $mode ) );
	}
}
