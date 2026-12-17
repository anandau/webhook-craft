<?php
/**
 * Template interpolation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use Closure;
use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * Interpolates a template (ARCHITECTURE.md §7.2, ADR-0012 grammar).
 *
 * - Scalars only: strings as they are, integers in decimal, decimals with their exact digits,
 *   booleans as `true`/`false`, datetimes as their RFC3339 text.
 * - Objects and lists are `webhook_craft_template_reference_not_scalar`; null is
 *   `webhook_craft_template_reference_null`. Neither is stringified implicitly.
 * - A missing reference makes the whole template missing, so the node's missing-value policy
 *   applies; unresolved token text is never written. Later tokens are not resolved.
 * - Resolved values are inserted as text and never parsed again.
 * - The result is bounded by the outbound body limit (`webhook_craft_value_too_large`).
 */
final class TemplateInterpolator {

	/**
	 * Renders a template.
	 *
	 * @param string  $template Template text, already validated.
	 * @param Closure $resolve  Resolves a reference in the node's scope.
	 * @param Path    $path     Location of the `template` member.
	 * @return DataValue A string, or missing.
	 * @throws EvaluationException When the template or a value is invalid.
	 *
	 * @phpstan-param Closure(string, Path): DataValue $resolve
	 */
	public static function render( string $template, Closure $resolve, Path $path ): DataValue {
		if ( 1 !== preg_match( '//u', $template ) ) {
			throw new EvaluationException( 'webhook_craft_invalid_utf8', $path );
		}

		if ( preg_match_all( '/./su', $template ) > FlowSchema::MAX_TEMPLATE_CHARACTERS ) {
			throw new EvaluationException( 'webhook_craft_template_too_long', $path );
		}

		try {
			$segments = TemplateParser::parse( $template );
		} catch ( InvalidArgumentException $e ) {
			throw new EvaluationException( $e->getMessage(), $path );
		}

		$output = '';
		foreach ( $segments as $segment ) {
			if ( TemplateParser::REFERENCE !== $segment['type'] ) {
				$output .= $segment['value'];
				continue;
			}

			$value = $resolve( $segment['value'], $path );
			if ( $value->is_missing() ) {
				return DataValue::missing();
			}

			$output .= self::text( $value, $path );
			if ( strlen( $output ) > FlowSchema::MAX_BODY_BYTES ) {
				throw new EvaluationException( 'webhook_craft_value_too_large', $path );
			}
		}

		return DataValue::string( $output );
	}

	/**
	 * The text of a present scalar.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 * @throws EvaluationException When the value is not an interpolable scalar.
	 */
	private static function text( DataValue $value, Path $path ): string {
		$type = $value->type();
		$raw  = $value->raw();

		if ( ValueType::NULL === $type ) {
			throw new EvaluationException( 'webhook_craft_template_reference_null', $path );
		}

		if ( is_bool( $raw ) ) {
			return $raw ? 'true' : 'false';
		}

		if ( is_int( $raw ) ) {
			return (string) $raw;
		}

		if ( is_string( $raw ) && ValueType::JSON_NUMBER !== $type ) {
			return $raw;
		}

		throw new EvaluationException( 'webhook_craft_template_reference_not_scalar', $path );
	}
}
