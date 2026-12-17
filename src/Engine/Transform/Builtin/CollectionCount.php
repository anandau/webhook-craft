<?php
/**
 * Transformer collection.count.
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
 * `collection.count`: the number of elements (not a quantity sum).
 */
final class CollectionCount extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.count',
			'Count elements',
			'Counts the elements of a list.',
			'collection',
			array( ValueType::LIST ),
			array( ValueType::INTEGER ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => array( 'A', 'B', 'C' ),
					'output' => 3,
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
		return DataValue::integer( count( $input->list_items() ) );
	}
}
