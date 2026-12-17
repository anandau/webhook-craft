<?php
/**
 * Transformer text.trim.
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
 * `text.trim`: removes leading and trailing Unicode whitespace (the White_Space property).
 * Zero-width characters such as U+200B are not whitespace and are kept.
 */
final class TextTrim extends BuiltinTransformer {

	private const WHITESPACE = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

	/**
	 * Definition.
	 */
	protected function build_definition(): TransformerDefinition {
		return new TransformerDefinition(
			'text.trim',
			'Trim whitespace',
			'Removes leading and trailing Unicode whitespace.',
			'text',
			array( ValueType::STRING ),
			array( ValueType::STRING ),
			array( 'type' => 'object' ),
			false,
			array(
				array(
					'input'  => '  ramesh sharma ',
					'output' => 'ramesh sharma',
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
	 * @throws TransformException When the input is not valid UTF-8.
	 */
	public function transform( DataValue $input, array $options, TransformContext $context ): DataValue {
		// Linear time: the leading run is anchored, and a trailing run is only tried where a
		// whitespace run starts (the lookbehind), so an internal run is scanned once rather
		// than once per character (which would be quadratic).
		$whitespace = '[' . self::WHITESPACE . ']';
		$trimmed    = preg_replace( '/^' . $whitespace . '++|(?<!' . $whitespace . ')' . $whitespace . '++\z/u', '', self::text( $input ) );
		if ( null === $trimmed ) {
			throw new TransformException( 'webhook_craft_invalid_utf8' );
		}

		return DataValue::string( $trimmed );
	}
}
