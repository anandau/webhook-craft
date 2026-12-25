<?php
/**
 * Trace value descriptions.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Describes a node's final value for the trace, redacted by default (ADR-0014, decision D8).
 *
 * - Every value is described by its type and sensitivity, including `missing`. Lists and
 *   objects add their size.
 * - A scalar of standard sensitivity adds a preview: its text, cut to PREVIEW_CHARACTERS code
 *   points with a trailing `…`.
 * - A personal value is never previewed: it is marked `redacted`. Revealing it needs a
 *   capability and an explicit request, which later phases add outside the engine.
 * - Intermediate transform results are never described with a value; the pipeline records
 *   only their type and sensitivity.
 * - With `$reveal`, for a trace of made-up sample data only, every scalar is previewed and
 *   the pipeline describes each step's result too (ADR-0014 §5 amendment).
 */
final class TraceValue {

	public const PREVIEW_CHARACTERS = 64;

	/**
	 * Trace attributes for a value.
	 *
	 * @param DataValue   $value       Value, possibly missing.
	 * @param Sensitivity $sensitivity Sensitivity of the data it was built from.
	 * @param bool        $reveal      Whether a personal scalar is previewed too: only for
	 *                                 made-up sample data.
	 * @return array<string, string|int|bool>
	 */
	public static function describe( DataValue $value, Sensitivity $sensitivity, bool $reveal = false ): array {
		if ( $value->is_missing() ) {
			return array(
				'type'        => 'missing',
				'sensitivity' => $sensitivity->value,
			);
		}

		$type       = $value->type();
		$attributes = array(
			'type'        => $type->value,
			'sensitivity' => $sensitivity->value,
		);

		if ( ValueType::LIST === $type ) {
			$attributes['count'] = count( $value->list_items() );

			return $attributes;
		}

		if ( ValueType::OBJECT === $type ) {
			$attributes['count'] = count( $value->object_entries() );

			return $attributes;
		}

		if ( Sensitivity::STANDARD !== $sensitivity && ! $reveal ) {
			$attributes['redacted'] = true;

			return $attributes;
		}

		$preview = self::preview( $value );
		if ( null !== $preview ) {
			$attributes['preview'] = $preview;
		}

		return $attributes;
	}

	/**
	 * The text of a scalar, cut to PREVIEW_CHARACTERS code points; null when it is not valid
	 * UTF-8.
	 *
	 * @param DataValue $value Present scalar.
	 */
	private static function preview( DataValue $value ): ?string {
		$raw = $value->raw();
		if ( is_bool( $raw ) ) {
			return $raw ? 'true' : 'false';
		}

		if ( null === $raw ) {
			return 'null';
		}

		$text = is_int( $raw ) ? (string) $raw : ( is_string( $raw ) ? $raw : null );
		if ( null === $text || 1 !== preg_match( '/^.{0,' . self::PREVIEW_CHARACTERS . '}/su', $text, $match ) ) {
			return null;
		}

		return strlen( $match[0] ) < strlen( $text ) ? $match[0] . '…' : $text;
	}
}
