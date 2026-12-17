<?php
/**
 * Transformer text.default.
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
 * `text.default`: replaces a missing or null value, and optionally an empty string, with the
 * `value` option. It accepts missing input. `false` and `0` are values and are never replaced.
 */
final class TextDefault extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.default',
			'Default value',
			'Replaces a missing or null value, and optionally an empty string.',
			'text',
			ValueType::data_types(),
			ValueType::data_types(),
			array(
				'type'       => 'object',
				'properties' => array(
					'value'             => array(),
					'when_empty_string' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'required'   => array( 'value' ),
			),
			true,
			array(
				array(
					'input'   => null,
					'options' => array( 'value' => 'Customer' ),
					'output'  => 'Customer',
				),
			)
		);
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input, possibly missing.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the `value` option is absent.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$fallback = self::option( $options, 'value' );
		if ( null === $fallback || $fallback->is_missing() ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		if ( $input->is_missing() || ValueType::NULL === $input->type() ) {
			return $fallback;
		}

		if ( ValueType::STRING === $input->type() && '' === $input->raw() && self::boolean_option( $options, 'when_empty_string', false ) ) {
			return $fallback;
		}

		return $input;
	}
}
