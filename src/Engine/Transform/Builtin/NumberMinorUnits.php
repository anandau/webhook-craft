<?php
/**
 * Transformer number.minor_units.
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
use WPVibes\WebhookCraft\Engine\Number\CurrencyMinorUnits;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * `number.minor_units`: an amount as a whole number of its smallest unit ("849.00" INR is
 * 84900; "500" JPY is 500). The scale comes from exactly one of `currency` (an ISO 4217 code,
 * from the generated CurrencyMinorUnits table) or `scale`. The conversion is exact: an amount
 * with more non-zero decimals than the scale is refused (`webhook_craft_inexact_amount`),
 * never rounded; round it first if that is wanted. A result outside the integer range is
 * `webhook_craft_number_overflow`.
 */
final class NumberMinorUnits extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.minor_units',
			'Minor units',
			'Converts an amount to a whole number of its smallest currency unit, such as paise or cents.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::INTEGER ),
			array(
				'type'       => 'object',
				'properties' => array(
					'currency' => array(
						'type'      => 'string',
						'minLength' => 3,
						'maxLength' => 3,
					),
					'scale'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 4,
					),
				),
			),
			false,
			array(
				array(
					'input'       => '849.00',
					'input_type'  => 'decimal',
					'options'     => array( 'currency' => 'INR' ),
					'output'      => 84900,
					'output_type' => 'integer',
				),
			)
		);
	}

	/**
	 * Exactly one of `currency` and `scale`; a currency must be in the ISO 4217 table.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When neither or both are given, or the currency is unknown.
	 */
	public function validate_options( array $options ): void {
		self::scale( $options );
	}

	/**
	 * The scale the options name.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When neither or both are given, or the currency is unknown.
	 */
	private static function scale( array $options ): int {
		$currency = self::option( $options, 'currency' );
		$scale    = self::option( $options, 'scale' );
		if ( ( null === $currency ) === ( null === $scale ) ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		if ( null !== $scale ) {
			return self::integer_option( $options, 'scale', 0 );
		}

		$code = self::string_option( $options, 'currency', '' );
		if ( ! isset( CurrencyMinorUnits::UNITS[ $code ] ) ) {
			throw new TransformException( 'webhook_craft_unknown_currency' );
		}

		return CurrencyMinorUnits::UNITS[ $code ];
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the amount has more decimals than the scale, or overflows.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$amount = self::number_text( $input );
		$scale  = self::scale( $options );

		try {
			$exact = DecimalMath::round( $amount, $scale, DecimalMath::DOWN );
			if ( 0 !== DecimalMath::compare( $exact, $amount ) ) {
				throw new TransformException( 'webhook_craft_inexact_amount' );
			}

			$negative = str_starts_with( $exact, '-' );
			$digits   = ltrim( str_replace( '.', '', ltrim( $exact, '-' ) ), '0' );
			if ( '' === $digits ) {
				return DataValue::integer( 0 );
			}

			return DataValue::integer_from_string( ( $negative ? '-' : '' ) . $digits );
		} catch ( InvalidArgumentException ) {
			throw new TransformException( 'webhook_craft_number_overflow' );
		}
	}
}
