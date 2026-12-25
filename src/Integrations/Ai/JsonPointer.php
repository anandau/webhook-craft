<?php
/**
 * JSON Pointer reads and writes on data values.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * RFC 6901 pointers over a definition's objects and lists. A list segment is a decimal index
 * without leading zeros; `-` and any other segment do not address a list element.
 */
final class JsonPointer {

	/**
	 * The segments of a pointer, or null when it is not a pointer.
	 *
	 * @param string $pointer Pointer, `` for the whole value.
	 * @return list<string>|null
	 */
	public static function segments( string $pointer ): ?array {
		if ( '' === $pointer ) {
			return array();
		}

		if ( '/' !== $pointer[0] || 1 === preg_match( '/~(?![01])/', $pointer ) ) {
			return null;
		}

		return array_map( static fn ( string $segment ): string => str_replace( array( '~1', '~0' ), array( '/', '~' ), $segment ), explode( '/', substr( $pointer, 1 ) ) );
	}

	/**
	 * A pointer from segments.
	 *
	 * @param string[] $segments Segments.
	 * @phpstan-param list<string> $segments
	 */
	public static function of( array $segments ): string {
		$pointer = '';
		foreach ( $segments as $segment ) {
			$pointer .= '/' . str_replace( array( '~', '/' ), array( '~0', '~1' ), $segment );
		}

		return $pointer;
	}

	/**
	 * The value at a pointer, or null when there is none.
	 *
	 * @param DataValue $value    Value.
	 * @param string[]  $segments Segments.
	 * @phpstan-param list<string> $segments
	 */
	public static function get( DataValue $value, array $segments ): ?DataValue {
		foreach ( $segments as $segment ) {
			$value = self::child( $value, $segment );
			if ( null === $value ) {
				return null;
			}
		}

		return $value;
	}

	/**
	 * A copy of a value with the value at a pointer replaced, or null when the pointer does
	 * not address an existing value. An object member that does not exist yet is added last.
	 *
	 * @param DataValue $value       Value.
	 * @param string[]  $segments    Segments, at least one.
	 * @param DataValue $replacement New value.
	 * @phpstan-param list<string> $segments
	 */
	public static function set( DataValue $value, array $segments, DataValue $replacement ): ?DataValue {
		if ( array() === $segments ) {
			return $replacement;
		}

		$segment = array_shift( $segments );
		if ( ValueType::OBJECT === $value->type() ) {
			$entries = array();
			$found   = false;
			foreach ( $value->object_entries() as list( $key, $member ) ) {
				if ( $key === $segment ) {
					$member = self::set( $member, $segments, $replacement );
					if ( null === $member ) {
						return null;
					}
					$found = true;
				}
				$entries[] = array( $key, $member );
			}
			if ( ! $found ) {
				if ( array() !== $segments ) {
					return null;
				}
				$entries[] = array( $segment, $replacement );
			}

			return DataValue::object_from_entries( $entries );
		}

		$index = self::index( $value, $segment );
		if ( null === $index ) {
			return null;
		}

		$items  = $value->list_items();
		$member = self::set( $items[ $index ], $segments, $replacement );
		if ( null === $member ) {
			return null;
		}
		$items[ $index ] = $member;

		return DataValue::list_of( $items );
	}

	/**
	 * A member or element.
	 *
	 * @param DataValue $value   Container.
	 * @param string    $segment Segment.
	 */
	private static function child( DataValue $value, string $segment ): ?DataValue {
		if ( ValueType::OBJECT === $value->type() ) {
			foreach ( $value->object_entries() as list( $key, $member ) ) {
				if ( $key === $segment ) {
					return $member;
				}
			}

			return null;
		}

		$index = self::index( $value, $segment );

		return null === $index ? null : $value->list_items()[ $index ];
	}

	/**
	 * A list index, or null when the value is not a list or the segment not one of its
	 * indexes.
	 *
	 * @param DataValue $value   Value.
	 * @param string    $segment Segment.
	 */
	private static function index( DataValue $value, string $segment ): ?int {
		if ( ValueType::LIST !== $value->type() || 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,5})$/D', $segment ) ) {
			return null;
		}

		$index = (int) $segment;

		return $index < count( $value->list_items() ) ? $index : null;
	}
}
