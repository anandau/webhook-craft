<?php
/**
 * Transformer currency.format.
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
use WPVibes\WebhookCraft\Engine\Number\CurrencyMinorUnits;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;
use WPVibes\WebhookCraft\Engine\Number\NumberText;

/**
 * `currency.format`: an amount as display text in a named currency, such as "₹849.00". The
 * decimals are the currency's ISO 4217 minor units (JPY 0, INR 2, BHD 3). The symbol, its
 * position, an optional space and the separators are explicit options; no locale data and no
 * currency conversion are used. A negative amount starts with "-". The currency is a fixed
 * option: the amount is not checked against the order's own currency.
 */
final class CurrencyFormat extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'currency.format',
			'Format currency',
			'Writes an amount as text with a currency symbol, using the currency\'s standard decimals.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'currency'            => array(
						'type'      => 'string',
						'minLength' => 3,
						'maxLength' => 3,
					),
					'symbol'              => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 8,
					),
					'position'            => array(
						'type'    => 'string',
						'enum'    => array( 'before', 'after' ),
						'default' => 'before',
					),
					'space'               => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'decimal_separator'   => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 4,
						'default'   => '.',
					),
					'thousands_separator' => array(
						'type'      => 'string',
						'maxLength' => 4,
						'default'   => '',
					),
					'grouping'            => array(
						'type'    => 'string',
						'enum'    => NumberText::GROUPINGS,
						'default' => NumberText::GROUPING_STANDARD,
					),
					'mode'                => array(
						'type'    => 'string',
						'enum'    => DecimalMath::MODES,
						'default' => DecimalMath::HALF_UP,
					),
				),
				'required'   => array( 'currency', 'symbol' ),
			),
			false,
			array(
				array(
					'input'      => '849',
					'input_type' => 'decimal',
					'options'    => array(
						'currency' => 'INR',
						'symbol'   => '₹',
					),
					'output'     => '₹849.00',
				),
			)
		);
	}

	/**
	 * The currency must be in the ISO 4217 table.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When the currency is unknown.
	 */
	public function validate_options( array $options ): void {
		if ( ! isset( CurrencyMinorUnits::UNITS[ self::string_option( $options, 'currency', '' ) ] ) ) {
			throw new TransformException( 'webhook_craft_unknown_currency' );
		}
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the options are invalid, or the result is too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$this->validate_options( $options );

		$formatted = NumberText::format(
			self::number_text( $input ),
			CurrencyMinorUnits::UNITS[ self::string_option( $options, 'currency', '' ) ],
			self::string_option( $options, 'mode', DecimalMath::HALF_UP ),
			self::string_option( $options, 'decimal_separator', '.' ),
			self::string_option( $options, 'thousands_separator', '' ),
			self::string_option( $options, 'grouping', NumberText::GROUPING_STANDARD )
		);

		$symbol = self::string_option( $options, 'symbol', '' );
		$space  = self::boolean_option( $options, 'space', false ) ? ' ' : '';
		$text   = 'after' === self::string_option( $options, 'position', 'before' )
			? $formatted['text'] . $space . $symbol
			: $symbol . $space . $formatted['text'];

		return self::string_result( ( $formatted['negative'] ? '-' : '' ) . $text );
	}
}
