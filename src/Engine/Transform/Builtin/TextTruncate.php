<?php
/**
 * Transformer text.truncate.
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
 * `text.truncate`: limits text to `max_characters` Unicode code points, including the suffix,
 * which is added only when the text is cut. Code points are counted, not grapheme clusters, so
 * a combining mark can be separated from its base character.
 */
final class TextTruncate extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.truncate',
			'Truncate text',
			'Limits text to a number of characters, including an optional suffix.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'max_characters' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 10000,
					),
					'suffix'         => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
				),
				'required'   => array( 'max_characters' ),
			),
			false,
			array(
				array(
					'input'   => 'Ker Sangri Pickle',
					'options' => array(
						'max_characters' => 10,
						'suffix'         => '…',
					),
					'output'  => 'Ker Sangr…',
				),
			)
		);
	}

	/**
	 * The suffix must leave room for at least one character of the text.
	 *
	 * @param array<string, mixed> $options Options.
	 * @throws TransformException When the suffix is as long as the limit.
	 */
	public function validate_options( array $options ): void {
		$limit  = self::integer_option( $options, 'max_characters', 1 );
		$suffix = self::string_option( $options, 'suffix', '' );

		if ( self::code_points( $suffix ) >= $limit ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}
	}

	/**
	 * Transforms a value.
	 *
	 * @param DataValue            $input   Input.
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the input is not valid UTF-8.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$text   = self::text( $input );
		$limit  = self::integer_option( $options, 'max_characters', 1 );
		$suffix = self::string_option( $options, 'suffix', '' );

		if ( self::code_points( $text ) <= $limit ) {
			return DataValue::string( $text );
		}

		$keep = $limit - self::code_points( $suffix );
		if ( $keep < 1 || 1 !== preg_match( '/^.{' . $keep . '}/su', $text, $match ) ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return DataValue::string( $match[0] . $suffix );
	}
}
