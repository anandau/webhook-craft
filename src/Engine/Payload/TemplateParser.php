<?php
/**
 * Template parser.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Engine\Data\FieldReference;

/**
 * Parses template text into literal and reference segments (ARCHITECTURE.md §7.2, ADR-0012).
 *
 * Grammar:
 * - `{{` + reference + `}}` is a token. The reference is exactly a field reference
 *   (`order.number`, `item.name` or `index`) with no spaces, expressions or filters.
 * - A backslash immediately before `{{` makes `{{` literal; the backslash is removed. Any
 *   other backslash is literal text. A literal backslash followed by a token cannot be
 *   written in v1.
 * - `}}` outside a token is literal text.
 * - An unclosed `{{` or an invalid reference is an error.
 *
 * Interpolation (checkpoint 1B) never re-parses resolved values.
 */
final class TemplateParser {

	public const TEXT      = 'text';
	public const REFERENCE = 'reference';

	/**
	 * Parses a template.
	 *
	 * @param string $template Template text.
	 * @return list<array{type: string, value: string}> Segments; adjacent text is merged.
	 * @throws InvalidArgumentException When the template is malformed.
	 */
	public static function parse( string $template ): array {
		$segments = array();
		$text     = '';
		$offset   = 0;
		$length   = strlen( $template );

		while ( $offset < $length ) {
			$open = strpos( $template, '{{', $offset );

			if ( false === $open ) {
				$text  .= substr( $template, $offset );
				$offset = $length;
				break;
			}

			if ( $open > $offset && '\\' === $template[ $open - 1 ] ) {
				$text  .= substr( $template, $offset, $open - 1 - $offset ) . '{{';
				$offset = $open + 2;
				continue;
			}

			$close = strpos( $template, '}}', $open + 2 );
			if ( false === $close ) {
				throw new InvalidArgumentException( 'webhook_craft_template_unclosed_token' );
			}

			$reference = substr( $template, $open + 2, $close - $open - 2 );

			try {
				FieldReference::parse( $reference );
			} catch ( InvalidArgumentException $e ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stable code and location; never output, the REST layer maps it to an escaped error (ADR-0001, D76).
				throw new InvalidArgumentException( 'webhook_craft_template_invalid_reference', 0, $e );
			}

			$text .= substr( $template, $offset, $open - $offset );
			if ( '' !== $text ) {
				$segments[] = array(
					'type'  => self::TEXT,
					'value' => $text,
				);

				$text = '';
			}

			$segments[] = array(
				'type'  => self::REFERENCE,
				'value' => $reference,
			);

			$offset = $close + 2;
		}

		if ( '' !== $text ) {
			$segments[] = array(
				'type'  => self::TEXT,
				'value' => $text,
			);
		}

		return $segments;
	}
}
