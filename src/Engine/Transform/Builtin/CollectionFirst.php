<?php
/**
 * Transformer collection.first.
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
 * `collection.first`: the first element, or missing for an empty list, so the node's missing-value
 * policy applies.
 */
final class CollectionFirst extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.first',
			'First element',
			'Returns the first element of a list.',
			'collection',
			array( ValueType::LIST ),
			ValueType::data_types(),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => array( 'A', 'B', 'C' ),
					'output' => 'A',
				),
			),
			1,
			true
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
		$items = $input->list_items();
		if ( array() === $items ) {
			return DataValue::missing();
		}

		return $items[0];
	}
}
