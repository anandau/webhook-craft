<?php
/**
 * Transformer collection.join.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;

/**
 * `collection.join`: joins scalar elements with a separator. Strings, integers, decimals,
 * booleans and datetimes are written as in templates. Null elements, nested lists and objects
 * are errors; nothing is stringified implicitly.
 */
final class CollectionJoin extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'collection.join',
			'Join list',
			'Joins list elements into text with a separator.',
			'collection',
			array( ValueType::LIST ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'separator' => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
				),
			),
			false,
			array(
				array(
					'input'   => array( 'A', 'B' ),
					'options' => array( 'separator' => "\n" ),
					'output'  => "A\nB",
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
	 * @throws TransformException When an element is not a scalar, or the result is too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$separator = self::string_option( $options, 'separator', '' );
		$parts     = array();
		$length    = 0;

		foreach ( $input->list_items() as $item ) {
			$raw = $item->raw();
			if ( ! in_array( $item->type(), self::text_scalars(), true ) ) {
				throw new TransformException( 'webhook_craft_collection_item_not_scalar' );
			}

			$text    = is_bool( $raw ) ? ( $raw ? 'true' : 'false' ) : ( is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : '' ) );
			$length += strlen( $text ) + ( array() === $parts ? 0 : strlen( $separator ) );
			if ( $length > FlowSchema::MAX_BODY_BYTES ) {
				throw new TransformException( 'webhook_craft_value_too_large' );
			}
			$parts[] = $text;
		}

		return self::string_result( implode( $separator, $parts ) );
	}
}
