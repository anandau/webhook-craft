<?php
/**
 * Base for built-in transformers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform\Builtin;

use DateTimeZone;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Domain\Registry\TransformerDefinition;
use WPVibes\WebhookCraft\Domain\Transform\TransformContext;
use WPVibes\WebhookCraft\Domain\Transform\TransformException;
use WPVibes\WebhookCraft\Engine\Number\DecimalMath;

/**
 * Shared helpers for the built-in transformers. Options have already passed the definition's
 * option schema when transform() runs (TransformPipeline), so the accessors only narrow types.
 * Inputs are typed; the pipeline has checked them against the accepted types.
 */
abstract class BuiltinTransformer implements TransformerInterface {

	/**
	 * Cached definition.
	 *
	 * @var TransformerDefinition|null
	 */
	private ?TransformerDefinition $definition = null;

	/**
	 * Builds the definition.
	 */
	abstract protected function build_definition(): TransformerDefinition;

	/**
	 * Definition.
	 */
	final public function definition(): TransformerDefinition {
		$this->definition ??= $this->build_definition();

		return $this->definition;
	}

	/**
	 * Cross-field option rules beyond the schema. None by default.
	 *
	 * @param array<string, mixed> $options Options.
	 */
	public function validate_options( array $options ): void {
	}

	/**
	 * Scalar types that templates and joins can write as text.
	 *
	 * @return list<ValueType>
	 */
	final protected static function text_scalars(): array {
		return array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL, ValueType::BOOLEAN, ValueType::DATETIME );
	}

	/**
	 * An option, or null when absent.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param string               $key     Key.
	 */
	final protected static function option( array $options, string $key ): ?DataValue {
		$value = $options[ $key ] ?? null;

		return $value instanceof DataValue ? $value : null;
	}

	/**
	 * A string option.
	 *
	 * @param array<string, mixed> $options  Options.
	 * @param string               $key      Key.
	 * @param string               $fallback Value when absent.
	 * @throws TransformException When present with another type.
	 */
	final protected static function string_option( array $options, string $key, string $fallback ): string {
		$value = self::option( $options, $key );
		if ( null === $value ) {
			return $fallback;
		}

		$raw = $value->raw();
		if ( ValueType::STRING !== $value->type() || ! is_string( $raw ) ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return $raw;
	}

	/**
	 * An integer option.
	 *
	 * @param array<string, mixed> $options  Options.
	 * @param string               $key      Key.
	 * @param int                  $fallback Value when absent.
	 * @throws TransformException When present with another type.
	 */
	final protected static function integer_option( array $options, string $key, int $fallback ): int {
		$value = self::option( $options, $key );
		if ( null === $value ) {
			return $fallback;
		}

		$raw = $value->raw();
		if ( ! is_int( $raw ) ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return $raw;
	}

	/**
	 * A boolean option.
	 *
	 * @param array<string, mixed> $options  Options.
	 * @param string               $key      Key.
	 * @param bool                 $fallback Value when absent.
	 * @throws TransformException When present with another type.
	 */
	final protected static function boolean_option( array $options, string $key, bool $fallback ): bool {
		$value = self::option( $options, $key );
		if ( null === $value ) {
			return $fallback;
		}

		$raw = $value->raw();
		if ( ! is_bool( $raw ) ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return $raw;
	}

	/**
	 * The text of a string input.
	 *
	 * @param DataValue $input Input.
	 * @throws TransformException When the input is not a string, or is larger than the body limit.
	 */
	final protected static function text( DataValue $input ): string {
		$raw = $input->raw();
		if ( ValueType::STRING !== $input->type() || ! is_string( $raw ) ) {
			throw new TransformException( 'webhook_craft_transform_type_mismatch' );
		}

		// Bounds the work and any expansion (such as full case mapping) before it starts.
		if ( strlen( $raw ) > FlowSchema::MAX_BODY_BYTES ) {
			throw new TransformException( 'webhook_craft_value_too_large' );
		}

		return $raw;
	}

	/**
	 * A string result, bounded by the outbound body limit so no step can build unbounded text.
	 *
	 * @param string $text Text.
	 * @throws TransformException When the text is too large.
	 */
	final protected static function string_result( string $text ): DataValue {
		if ( strlen( $text ) > FlowSchema::MAX_BODY_BYTES ) {
			throw new TransformException( 'webhook_craft_value_too_large' );
		}

		return DataValue::string( $text );
	}

	/**
	 * Number of Unicode code points in valid UTF-8 text.
	 *
	 * @param string $text Text.
	 * @throws TransformException When the text is not valid UTF-8.
	 */
	final protected static function code_points( string $text ): int {
		$count = preg_match_all( '/./su', $text );
		if ( false === $count ) {
			throw new TransformException( 'webhook_craft_invalid_utf8' );
		}

		return $count;
	}

	/**
	 * The canonical text of an integer or decimal input.
	 *
	 * @param DataValue $input Input.
	 * @throws TransformException When the input is not an integer or decimal.
	 */
	final protected static function number_text( DataValue $input ): string {
		$raw = $input->raw();
		if ( ValueType::INTEGER === $input->type() && is_int( $raw ) ) {
			return (string) $raw;
		}

		if ( ValueType::DECIMAL === $input->type() && is_string( $raw ) ) {
			return $raw;
		}

		throw new TransformException( 'webhook_craft_transform_type_mismatch' );
	}

	/**
	 * A decimal option written as text, such as `"0.18"`: canonical, and short enough for
	 * exact arithmetic (DecimalMath::MAX_OPERAND_DIGITS).
	 *
	 * @param array<string, mixed> $options Options.
	 * @param string               $key     Key.
	 * @throws TransformException When absent, or not a canonical decimal.
	 */
	final protected static function decimal_option( array $options, string $key ): string {
		$text = self::string_option( $options, $key, '' );
		if ( ! DecimalMath::is_canonical( $text ) || DecimalMath::digit_count( $text ) > DecimalMath::MAX_OPERAND_DIGITS ) {
			throw new TransformException( 'webhook_craft_invalid_transform_options' );
		}

		return $text;
	}

	/**
	 * The `timezone` option as a zone, or the site timezone when it is absent. Only IANA
	 * identifiers are accepted, never offsets or abbreviations.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param TransformContext     $context Context.
	 * @throws TransformException When the option is not an IANA timezone identifier.
	 */
	final protected static function timezone( array $options, TransformContext $context ): DateTimeZone {
		$name = self::string_option( $options, 'timezone', '' );
		if ( '' === $name ) {
			return $context->timezone;
		}

		return self::named_timezone( $name );
	}

	/**
	 * An IANA timezone identifier as a zone.
	 *
	 * @param string $name Identifier, such as `Asia/Kolkata`.
	 * @throws TransformException When it is not an IANA identifier.
	 */
	final protected static function named_timezone( string $name ): DateTimeZone {
		if ( ! in_array( $name, DateTimeZone::listIdentifiers(), true ) ) {
			throw new TransformException( 'webhook_craft_invalid_timezone' );
		}

		return new DateTimeZone( $name );
	}
}
