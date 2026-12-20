<?php
/**
 * Transformer number.format.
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
use WPVibes\WebhookCraft\Engine\Number\NumberText;

/**
 * `number.format`: a number as display text with exactly `decimals` places (rounded exactly
 * with `mode`), a decimal separator and an optional thousands separator with `standard`
 * (1,234,567) or `indian` (12,34,567) grouping. No locale data is used, so the result is the
 * same on every server. The result is text for people; send numbers as decimals.
 */
final class NumberFormat extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'number.format',
			'Format number',
			'Writes a number as text with fixed decimals and separators.',
			'number',
			array( ValueType::DECIMAL, ValueType::INTEGER ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'decimals'            => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 10,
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
				'required'   => array( 'decimals' ),
			),
			false,
			array(
				array(
					'input'      => '1234567.5',
					'input_type' => 'decimal',
					'options'    => array(
						'decimals'            => 2,
						'thousands_separator' => ',',
						'grouping'            => 'indian',
					),
					'output'     => '12,34,567.50',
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
	 * @throws TransformException When the options are invalid, or the result is too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$formatted = NumberText::format(
			self::number_text( $input ),
			self::integer_option( $options, 'decimals', 0 ),
			self::string_option( $options, 'mode', DecimalMath::HALF_UP ),
			self::string_option( $options, 'decimal_separator', '.' ),
			self::string_option( $options, 'thousands_separator', '' ),
			self::string_option( $options, 'grouping', NumberText::GROUPING_STANDARD )
		);

		return self::string_result( ( $formatted['negative'] ? '-' : '' ) . $formatted['text'] );
	}
}
