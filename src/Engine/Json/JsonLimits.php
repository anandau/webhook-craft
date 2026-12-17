<?php
/**
 * JSON value limits.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Json;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * Applies the strict decoder's value rules to an already constructed DataValue, so a
 * definition built in code is held to exactly the same limits as one decoded from JSON
 * (ADR-0011, ADR-0012).
 *
 * Depth semantics are shared with StrictJsonDecoder and JsonSerializer: the document root is
 * depth 1, and every value (scalar or container) has the depth of its nesting level, so `[1]`
 * contains a scalar at depth 2. Values are counted in document (pre-)order, scalars and
 * containers alike. The walk stops at the first violation, as the decoder does.
 */
final class JsonLimits {

	/**
	 * Values seen in the current walk.
	 *
	 * @var int
	 */
	private int $values = 0;

	/**
	 * Constructor.
	 *
	 * @param int $max_depth   Maximum value depth.
	 * @param int $max_values  Maximum number of values.
	 * @param int $min_integer Smallest accepted integer.
	 * @param int $max_integer Largest accepted integer.
	 */
	public function __construct(
		private readonly int $max_depth,
		private readonly int $max_values,
		private readonly int $min_integer,
		private readonly int $max_integer
	) {
	}

	/**
	 * Limits for flow configuration (the same as StrictJsonDecoder::for_configuration()).
	 */
	public static function for_configuration(): self {
		return new self(
			FlowSchema::MAX_JSON_DEPTH,
			FlowSchema::MAX_JSON_VALUES,
			FlowSchema::MIN_SAFE_JSON_INTEGER,
			FlowSchema::MAX_SAFE_JSON_INTEGER
		);
	}

	/**
	 * First violation in document order, or null.
	 *
	 * Codes match the decoder: `webhook_craft_json_too_deep`, `webhook_craft_json_too_many_values`,
	 * `webhook_craft_json_number_out_of_range`, `webhook_craft_json_invalid_utf8` (a malformed
	 * key is reported at its parent, so pointers are always valid UTF-8), plus `webhook_craft_invalid_json_value` for
	 * typed values JSON cannot carry (decimal, datetime, missing).
	 *
	 * @param DataValue $value Value.
	 * @return array{code: string, pointer: string}|null
	 */
	public function first_violation( DataValue $value ): ?array {
		$this->values = 0;

		return $this->walk( $value, Path::root(), 1 );
	}

	/**
	 * Walks one value.
	 *
	 * @param DataValue $value Value.
	 * @param Path      $path  Location.
	 * @param int       $depth Depth.
	 * @return array{code: string, pointer: string}|null
	 */
	private function walk( DataValue $value, Path $path, int $depth ): ?array {
		if ( $depth > $this->max_depth ) {
			return self::violation( 'webhook_craft_json_too_deep', $path );
		}

		++$this->values;
		if ( $this->values > $this->max_values ) {
			return self::violation( 'webhook_craft_json_too_many_values', $path );
		}

		if ( $value->is_missing() ) {
			return self::violation( 'webhook_craft_invalid_json_value', $path );
		}

		$type = $value->type();

		if ( ValueType::INTEGER === $type ) {
			$integer = $value->raw();
			if ( ! is_int( $integer ) || $integer < $this->min_integer || $integer > $this->max_integer ) {
				return self::violation( 'webhook_craft_json_number_out_of_range', $path );
			}

			return null;
		}

		if ( ValueType::LIST === $type ) {
			foreach ( $value->list_items() as $index => $item ) {
				$violation = $this->walk( $item, $path->with( $index ), $depth + 1 );
				if ( null !== $violation ) {
					return $violation;
				}
			}

			return null;
		}

		if ( ValueType::OBJECT === $type ) {
			foreach ( $value->object_entries() as $entry ) {
				// Checked before descending, so every pointer built below is valid UTF-8.
				// A malformed key is reported at its parent.
				if ( ! self::is_utf8( $entry[0] ) ) {
					return self::violation( 'webhook_craft_json_invalid_utf8', $path );
				}

				$violation = $this->walk( $entry[1], $path->with( $entry[0] ), $depth + 1 );
				if ( null !== $violation ) {
					return $violation;
				}
			}

			return null;
		}

		if ( ValueType::STRING === $type ) {
			$text = $value->raw();

			return is_string( $text ) && self::is_utf8( $text ) ? null : self::violation( 'webhook_craft_json_invalid_utf8', $path );
		}

		if ( ValueType::NULL === $type || ValueType::BOOLEAN === $type ) {
			return null;
		}

		return self::violation( 'webhook_craft_invalid_json_value', $path );
	}

	/**
	 * Whether text is valid UTF-8.
	 *
	 * @param string $text Text.
	 */
	private static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}

	/**
	 * Builds a violation.
	 *
	 * @param string $code Code.
	 * @param Path   $path Location.
	 * @return array{code: string, pointer: string}
	 */
	private static function violation( string $code, Path $path ): array {
		return array(
			'code'    => $code,
			'pointer' => $path->to_pointer(),
		);
	}
}
