<?php
/**
 * Transformer text.split.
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
 * `text.split`: splits text at every occurrence of a non-empty literal delimiter into a list of
 * strings. `trim` trims each part (the whitespace of text.trim); `remove_empty` drops empty parts after that.
 * More than 500 parts (the map and filter limit) is an error, never a shortened list.
 */
final class TextSplit extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.split',
			'Split text',
			'Splits text into a list at each delimiter.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::LIST ),
			array(
				'type'       => 'object',
				'properties' => array(
					'delimiter'    => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 100,
					),
					'trim'         => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'remove_empty' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'required'   => array( 'delimiter' ),
			),
			false,
			array(
				array(
					'input'   => 'red, green,, blue',
					'options' => array(
						'delimiter'    => ',',
						'trim'         => true,
						'remove_empty' => true,
					),
					'output'  => array( 'red', 'green', 'blue' ),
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
	 * @throws TransformException When the delimiter is empty, the text is not valid UTF-8, or there are too many parts.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$text      = self::text( $input );
		$delimiter = self::string_option( $options, 'delimiter', '' );
		if ( '' === $delimiter ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}
		self::code_points( $text );

		$trim       = self::boolean_option( $options, 'trim', false );
		$empty      = self::boolean_option( $options, 'remove_empty', false );
		$items      = array();
		$whitespace = '[' . TextTrim::WHITESPACE . ']';
		foreach ( explode( $delimiter, $text ) as $part ) {
			if ( $trim ) {
				// The same whitespace and linear-time pattern as text.trim.
				$part = (string) preg_replace( '/^' . $whitespace . '++|(?<!' . $whitespace . ')' . $whitespace . '++\z/u', '', $part );
			}
			if ( $empty && '' === $part ) {
				continue;
			}
			if ( count( $items ) >= FlowSchema::MAX_LIST_ELEMENTS ) {
				throw new TransformException( 'webhook_craft_list_too_large' );
			}
			$items[] = DataValue::string( $part );
		}

		return DataValue::list_of( $items );
	}
}
