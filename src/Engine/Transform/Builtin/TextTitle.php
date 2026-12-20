<?php
/**
 * Transformer text.title.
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
use WPVibes\WebhookCraft\Engine\Transform\Unicode\CaseMap;

/**
 * `text.title`: upper-cases the first letter of each word and lower-cases the rest, with the
 * locale-independent Unicode case maps of text.upper and text.lower. A word is a run of
 * letters, marks, digits and apostrophes, so "o'neil" becomes "O'neil". Title-case forms
 * (such as "ǅ") and locale rules are not applied.
 */
final class TextTitle extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.title',
			'Title case',
			'Capitalizes the first letter of each word and lower-cases the rest.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'   => 'ramesh SHARMA',
					'options' => array(),
					'output'  => 'Ramesh Sharma',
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
		$result = preg_replace_callback(
			"/[\\p{L}\\p{M}\\p{N}'\u{2019}]+/u",
			static function ( array $word ): string {
				$first = (string) preg_replace( '/^(.).*\z/su', '$1', $word[0] );

				return strtr( $first, CaseMap::UPPER ) . strtr( substr( $word[0], strlen( $first ) ), CaseMap::LOWER );
			},
			self::text( $input )
		);

		if ( null === $result ) {
			throw new TransformException( 'webhook_craft_invalid_utf8' );
		}

		return self::string_result( $result );
	}
}
