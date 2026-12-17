<?php
/**
 * Transformer text.replace.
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
 * `text.replace`: replaces every occurrence of a literal, non-empty search text. No regular
 * expressions. Both texts are valid UTF-8, so matches always fall on character boundaries.
 */
final class TextReplace extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.replace',
			'Replace text',
			'Replaces every occurrence of a literal text.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'search'  => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 1000,
					),
					'replace' => array(
						'type'      => 'string',
						'maxLength' => 1000,
					),
				),
				'required'   => array( 'search', 'replace' ),
			),
			false,
			array(
				array(
					'input'   => 'A-B',
					'options' => array(
						'search'  => '-',
						'replace' => '/',
					),
					'output'  => 'A/B',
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
	 * @throws TransformException When the result would be too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$search  = self::string_option( $options, 'search', '' );
		$replace = self::string_option( $options, 'replace', '' );
		$text    = self::text( $input );

		if ( '' === $search ) {
			return DataValue::string( $text );
		}

		// Bound the result before building it: each occurrence grows the text by the difference.
		$growth = strlen( $replace ) - strlen( $search );
		if ( $growth > 0 && strlen( $text ) + substr_count( $text, $search ) * $growth > FlowSchema::MAX_BODY_BYTES ) {
			throw new TransformException( 'webhook_craft_value_too_large' );
		}

		return self::string_result( str_replace( $search, $replace, $text ) );
	}
}
