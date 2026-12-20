<?php
/**
 * Transformer date.timestamp.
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
 * `date.timestamp`: a datetime as Unix time in whole seconds (not milliseconds). A fraction of
 * a second is dropped, which rounds toward the earlier second.
 */
final class DateTimestamp extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'date.timestamp',
			'Unix timestamp',
			'Converts a date and time to Unix time in seconds.',
			'date',
			array( ValueType::DATETIME ),
			array( ValueType::INTEGER ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'       => '2026-12-16T06:00:00Z',
					'input_type'  => 'datetime',
					'options'     => array(),
					'output'      => 1797400800,
					'output_type' => 'integer',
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
	 * @throws TransformException When the input is not a datetime.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		return DataValue::integer( DateTimeValue::of( $input )->moment->getTimestamp() );
	}
}
