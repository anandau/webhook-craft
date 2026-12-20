<?php
/**
 * Transformer text.strip_html.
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
 * `text.strip_html`: plain text from HTML. Comments, and `script` and `style` elements with
 * their content, are removed (only those exact tag names: a custom element such as
 * `<script-widget>` is an ordinary tag, and its text is kept); other tags are removed and their text kept. A tag is `<`
 * followed by a letter, `/`, `!` or `?`, up to the next `>` outside quoted attribute values,
 * so "a < b" stays as text. Character references such as `&amp;` are then decoded once,
 * unless `decode_entities` is false, so the result may contain `<` as text. Whitespace is
 * kept as it is. The result is plain text for a payload, not sanitized HTML.
 */
final class TextStripHtml extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.strip_html',
			'Strip HTML',
			'Removes HTML tags and keeps the text.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array(
				'type'       => 'object',
				'properties' => array(
					'decode_entities' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			),
			false,
			array(
				array(
					'input'   => '<p>Fish &amp; chips</p>',
					'options' => array(),
					'output'  => 'Fish & chips',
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
	 * @throws TransformException When the text is not valid UTF-8, or the result is too large.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		$text = self::text( $input );
		self::code_points( $text );

		$text = preg_replace(
			array(
				'/<!--.*?(?:-->|\z)/su',
				'#<(script|style)(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>.*?(?:</\1(?=[\s/>])[^>]*+>|\z)#isu',
				'#<(?:/?[a-z][^\s/>]*+|!|\?)(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>#iu',
			),
			'',
			$text
		);
		if ( null === $text ) {
			throw new TransformException( 'webhook_craft_invalid_utf8' );
		}

		if ( self::boolean_option( $options, 'decode_entities', true ) ) {
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' );
		}

		return self::string_result( $text );
	}
}
