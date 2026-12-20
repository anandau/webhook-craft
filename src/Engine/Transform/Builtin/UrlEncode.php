<?php
/**
 * Transformer url.encode.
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
 * `url.encode`: percent-encodes text as RFC 3986 requires (every byte except unreserved
 * letters, digits and `-._~`), for a value placed in a URL by hand. Query parameters of the
 * destination are encoded by the request planner already; do not encode them twice.
 */
final class UrlEncode extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'url.encode',
			'URL-encode',
			'Percent-encodes text for use inside a URL.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'   => 'Ker Sangri & more',
					'options' => array(),
					'output'  => 'Ker%20Sangri%20%26%20more',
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

		return self::string_result( rawurlencode( $text ) );
	}
}
