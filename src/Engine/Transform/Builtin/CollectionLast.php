<?php
/**
 * Transformer collection.last.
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
 * `collection.last`: the last element, or missing for an empty list, so the node's missing-value
 * policy applies.
 */
final class CollectionLast extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.last',
			'Last element',
			'Returns the last element of a list.',
			'collection',
			array( ValueType::LIST ),
			ValueType::data_types(),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => array( 'A', 'B', 'C' ),
					'output' => 'C',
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

		return $items[ count( $items ) - 1 ];
	}
}
