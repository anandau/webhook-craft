<?php
/**
 * Shared definition validation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Validation helpers shared by definition value objects. Errors are stable codes only.
 */
final class DefinitionGuard {

	/**
	 * Asserts a namespaced stable ID.
	 *
	 * @param string $id ID.
	 * @throws RegistryException When invalid.
	 */
	public static function namespaced_id( string $id ): void {
		if ( ! StableId::is_namespaced( $id ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_stable_id' );
		}
	}

	/**
	 * Asserts a single-segment stable ID.
	 *
	 * @param string $id ID.
	 * @throws RegistryException When invalid.
	 */
	public static function simple_id( string $id ): void {
		if ( ! StableId::is_simple( $id ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_stable_id' );
		}
	}

	/**
	 * Asserts a non-empty, bounded label.
	 *
	 * @param string $label Label.
	 * @throws RegistryException When empty or too long.
	 */
	public static function label( string $label ): void {
		if ( '' === trim( $label ) || mb_strlen( $label ) > 191 ) {
			throw RegistryException::because( 'webhook_craft_invalid_label' );
		}
	}

	/**
	 * Asserts a positive implementation version.
	 *
	 * @param int $version Version.
	 * @throws RegistryException When below 1.
	 */
	public static function version( int $version ): void {
		if ( $version < 1 ) {
			throw RegistryException::because( 'webhook_craft_invalid_version' );
		}
	}

	/**
	 * Asserts a non-empty list of unique value types.
	 *
	 * @param array<int|string, mixed> $types Types.
	 * @throws RegistryException When empty, not a list, not ValueType or duplicated.
	 */
	public static function type_list( array $types ): void {
		if ( array() === $types || ! array_is_list( $types ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_type_list' );
		}

		$seen = array();
		foreach ( $types as $type ) {
			if ( ! $type instanceof ValueType || isset( $seen[ $type->value ] ) ) {
				throw RegistryException::because( 'webhook_craft_invalid_type_list' );
			}
			$seen[ $type->value ] = true;
		}
	}

	/**
	 * Serializes a list of value types.
	 *
	 * @param array $types Types.
	 * @return list<string>
	 *
	 * @phpstan-param list<ValueType> $types
	 */
	public static function type_names( array $types ): array {
		return array_map( static fn ( ValueType $type ): string => $type->value, $types );
	}
}
