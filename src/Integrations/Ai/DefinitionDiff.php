<?php
/**
 * Where a proposed definition differs from the current one.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * The changes from one definition to another as `add`, `remove` and `change` operations at
 * JSON Pointers (ADR-0032 §4). Objects are compared by key and lists by index; a value whose
 * type changes is one `change`. At most MAX operations are listed.
 */
final class DefinitionDiff {

	/**
	 * Most operations listed.
	 */
	public const MAX = 200;

	/**
	 * The operations, and whether the list was cut at MAX.
	 *
	 * @param DataValue $before Current definition.
	 * @param DataValue $after  Proposed definition.
	 * @return array{operations: list<array{op: string, pointer: string}>, truncated: bool}
	 */
	public static function between( DataValue $before, DataValue $after ): array {
		$operations = array();
		$truncated  = false;
		self::walk( $before, $after, array(), $operations, $truncated );

		return array(
			'operations' => $operations,
			'truncated'  => $truncated,
		);
	}

	/**
	 * Compares two values at one location.
	 *
	 * @param DataValue                                $before     Before.
	 * @param DataValue                                $after      After.
	 * @param string[]                                 $segments   Location.
	 * @param list<array{op: string, pointer: string}> $operations Operations so far.
	 * @param bool                                     $truncated  Whether MAX was reached.
	 * @phpstan-param list<string> $segments
	 */
	private static function walk( DataValue $before, DataValue $after, array $segments, array &$operations, bool &$truncated ): void {
		if ( $truncated ) {
			return;
		}

		$type = $before->type();
		if ( $type !== $after->type() ) {
			self::add( 'change', $segments, $operations, $truncated );

			return;
		}

		if ( ValueType::OBJECT === $type ) {
			$old = self::members( $before );
			$new = self::members( $after );
			foreach ( $old as $key => $member ) {
				$path = array_merge( $segments, array( (string) $key ) );
				if ( isset( $new[ $key ] ) ) {
					self::walk( $member, $new[ $key ], $path, $operations, $truncated );
				} else {
					self::add( 'remove', $path, $operations, $truncated );
				}
			}
			foreach ( array_keys( $new ) as $key ) {
				if ( ! isset( $old[ $key ] ) ) {
					self::add( 'add', array_merge( $segments, array( (string) $key ) ), $operations, $truncated );
				}
			}

			return;
		}

		if ( ValueType::LIST === $type ) {
			$old = $before->list_items();
			$new = $after->list_items();
			$max = max( count( $old ), count( $new ) );
			for ( $i = 0; $i < $max; $i++ ) {
				$path = array_merge( $segments, array( (string) $i ) );
				if ( ! isset( $new[ $i ] ) ) {
					self::add( 'remove', $path, $operations, $truncated );
				} elseif ( ! isset( $old[ $i ] ) ) {
					self::add( 'add', $path, $operations, $truncated );
				} else {
					self::walk( $old[ $i ], $new[ $i ], $path, $operations, $truncated );
				}
			}

			return;
		}

		if ( ! $before->equals( $after ) ) {
			self::add( 'change', $segments, $operations, $truncated );
		}
	}

	/**
	 * An object's members by key.
	 *
	 * @param DataValue $value Object.
	 * @return array<string, DataValue>
	 */
	private static function members( DataValue $value ): array {
		$members = array();
		foreach ( $value->object_entries() as list( $key, $member ) ) {
			$members[ $key ] = $member;
		}

		return $members;
	}

	/**
	 * Adds an operation unless MAX is reached.
	 *
	 * @param string                                   $op         Operation.
	 * @param string[]                                 $segments   Location.
	 * @param list<array{op: string, pointer: string}> $operations Operations so far.
	 * @param bool                                     $truncated  Whether MAX was reached.
	 * @phpstan-param list<string> $segments
	 */
	private static function add( string $op, array $segments, array &$operations, bool &$truncated ): void {
		if ( count( $operations ) >= self::MAX ) {
			$truncated = true;

			return;
		}

		$operations[] = array(
			'op'      => $op,
			'pointer' => JsonPointer::of( $segments ),
		);
	}
}
