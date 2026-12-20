<?php
/**
 * Transformer collection.sum.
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
 * `collection.sum`: the exact sum of a list of integers and decimals, as a decimal with the
 * largest scale of its elements ("598.00" + "251.00" is "849.00"). An empty list sums to "0".
 * Any other element (text, null, a list) is an error: map item quantities or totals first.
 */
final class CollectionSum extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.sum',
			'Sum list',
			'Adds up a list of numbers exactly.',
			'collection',
			array( ValueType::LIST ),
			array( ValueType::DECIMAL ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'       => array( 2, 1 ),
					'options'     => array(),
					'output'      => '3',
					'output_type' => 'decimal',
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
	 * @throws TransformException When an element is not a number, or the sum is too long.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$sum = '0';
		foreach ( $input->list_items() as $item ) {
			if ( ValueType::INTEGER !== $item->type() && ValueType::DECIMAL !== $item->type() ) {
				throw new TransformException( 'webhook_craft_collection_item_not_number' );
			}
			$sum = DecimalMath::add( $sum, self::number_text( $item ) );
		}

		return DataValue::decimal( $sum );
	}
}
