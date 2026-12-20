<?php
/**
 * Transformer collection.unique.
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
 * `collection.unique`: the list without repeated elements, keeping the first of each in its
 * place. Elements are equal only with the same type and exact value: `1` and `"1"` differ, and
 * so do the decimals `"1.0"` and `"1.00"`. Lists and objects compare by content, members in
 * order.
 */
final class CollectionUnique extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.unique',
			'Remove duplicates',
			'Removes repeated elements from a list, keeping the first of each.',
			'collection',
			array( ValueType::LIST ),
			array( ValueType::LIST ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'   => array( 'A', 'B', 'A' ),
					'options' => array(),
					'output'  => array( 'A', 'B' ),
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
		$seen  = array();
		$items = array();
		foreach ( $input->list_items() as $item ) {
			$key = self::identity( $item );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$items[]      = $item;
		}

		return DataValue::list_of( $items );
	}

	/**
	 * A text key that two values share exactly when they are equal by type and value.
	 *
	 * @param DataValue $value Value.
	 */
	private static function identity( DataValue $value ): string {
		$type = $value->type()->value;
		if ( ValueType::LIST === $value->type() ) {
			return $type . '[' . implode( ',', array_map( array( self::class, 'identity' ), $value->list_items() ) ) . ']';
		}

		if ( ValueType::OBJECT === $value->type() ) {
			$members = array();
			foreach ( $value->object_entries() as $entry ) {
				$members[] = strlen( $entry[0] ) . ':' . $entry[0] . '=' . self::identity( $entry[1] );
			}

			return $type . '{' . implode( ',', $members ) . '}';
		}

		$raw = $value->raw();

		return $type . ':' . ( is_bool( $raw ) ? ( $raw ? 'true' : 'false' ) : ( null === $raw ? '' : ( is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? strlen( $raw ) . ':' . $raw : '' ) ) ) );
	}
}
