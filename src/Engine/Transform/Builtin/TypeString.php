<?php
/**
 * Transformer type.string.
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
 * `type.string`: writes a scalar as text. Decimals keep their exact digits ("849.00"),
 * booleans become "true" or "false", datetimes keep their RFC3339 text. Null is not accepted.
 */
final class TypeString extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'type.string',
			'Convert to text',
			'Writes a scalar value as text.',
			'type',
			self::text_scalars(),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'      => '849.50',
					'input_type' => 'decimal',
					'output'     => '849.50',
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
		if ( is_bool( $raw ) ) {
			return DataValue::string( $raw ? 'true' : 'false' );
		}

		// Strings, decimals (canonical digits) and datetimes (RFC3339 text) are strings already.
		return DataValue::string( is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : '' ) );
	}
}
