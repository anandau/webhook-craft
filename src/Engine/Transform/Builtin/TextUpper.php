<?php
/**
 * Transformer text.upper.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Engine\Transform\Unicode\CaseMap;

/**
 * `text.upper`: locale-independent full Unicode case mapping from the generated CaseMap, so no
 * mbstring or intl is needed (ADR-0001). Full mappings may change the length ("ß" → "SS").
 * Not applied: final sigma, and the Turkish, Azeri and Lithuanian locale rules.
 */
final class TextUpper extends BuiltinTransformer {

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.upper',
			'Uppercase',
			'Converts text to uppercase.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => 'Jodhpur',
					'output' => 'JODHPUR',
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
		return self::string_result( strtr( self::text( $input ), CaseMap::UPPER ) );
	}
}
