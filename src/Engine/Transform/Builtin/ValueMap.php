<?php
/**
 * Transformer value.map.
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
use WPVibes\WebhookCraft\Engine\Data\ValueComparator;

/**
 * `value.map`: maps a scalar to another scalar through a list of `{from, to}` pairs. Matching
 * is type-strict (ValueComparator): `1` does not match `"1"`. Configuration JSON has no
 * decimals or datetimes, so those inputs only match through `unmatched`. `null` may be a
 * `from` value. Unmatched inputs are an error (default), kept, or mapped to null.
 */
final class ValueMap extends BuiltinTransformer {

	private const MAX_PAIRS = 100;

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		$scalars = array_merge( self::text_scalars(), array( ValueType::NULL ) );

		return new TransformerDefinition(
			'value.map',
			'Map values',
			'Maps each listed value to a replacement.',
			'value',
			$scalars,
			$scalars,
			array(
				'type'       => 'object',
				'properties' => array(
					'pairs'     => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => self::MAX_PAIRS,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'from' => array(),
								'to'   => array(),
							),
							'required'   => array( 'from', 'to' ),
						),
					),
					'unmatched' => array(
						'type'    => 'string',
						'enum'    => array( 'error', 'keep', 'null' ),
						'default' => 'error',
					),
				),
				'required'   => array( 'pairs' ),
			),
			false,
			array(
				array(
					'input'   => 'cod',
					'options' => array(
						'pairs' => array(
							array(
								'from' => 'cod',
								'to'   => 'Cash',
							),
						),
					),
					'output'  => 'Cash',
				),
			)
		);
	}

	/**
	 * Every `from` and `to` is a scalar, and every `from` is unique (type-strict).
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When a pair is invalid or a `from` repeats.
	 */
	public function validate_options( array $options ): void {
		$pairs = self::pairs( $options );
		foreach ( $pairs as $index => $pair ) {
			if ( $pair[0]->is_container() || $pair[1]->is_container() ) {
				throw new TransformException( 'webhook_craft_invalid_transform_options' );
			}
			for ( $earlier = 0; $earlier < $index; ++$earlier ) {
				if ( ValueComparator::equal( $pairs[ $earlier ][0], $pair[0] ) ) {
					throw new TransformException( 'webhook_craft_duplicate_mapping' );
				}
			}
		}
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the value is not mapped and `unmatched` is `error`.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		foreach ( self::pairs( $options ) as $pair ) {
			if ( ValueComparator::equal( $pair[0], $input ) ) {
				return $pair[1];
			}
		}

		$unmatched = self::string_option( $options, 'unmatched', 'error' );
		if ( 'keep' === $unmatched ) {
			return $input;
		}

		if ( 'null' === $unmatched ) {
			return DataValue::null();
		}

		throw new TransformException( 'webhook_craft_value_not_mapped' );
	}

	/**
	 * The `[from, to]` pairs.
	 *
	 * @param array<string, mixed> $options Options.
	 * @return list<array{0: DataValue, 1: DataValue}>
	 * @throws TransformException When the pairs are malformed.
	 */
	private static function pairs( array $options ): array {
		$list = self::option( $options, 'pairs' );
		if ( null === $list || ValueType::LIST !== $list->type() ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		$pairs = array();
		foreach ( $list->list_items() as $pair ) {
			if ( ValueType::OBJECT !== $pair->type() ) {
				throw new TransformException( 'webhook_craft_invalid_transform_options' );
			}
			$from = $pair->object_get( 'from' );
			$to   = $pair->object_get( 'to' );
			if ( $from->is_missing() || $to->is_missing() ) {
				throw new TransformException( 'webhook_craft_invalid_transform_options' );
			}
			$pairs[] = array( $from, $to );
		}

		return $pairs;
	}
}
