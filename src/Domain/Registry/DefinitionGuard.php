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

	public const MAX_LABEL_CHARACTERS = 191;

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
	 * Asserts a non-empty, valid UTF-8 label of at most MAX_LABEL_CHARACTERS code points.
	 *
	 * Counts code points with PCRE, which is always part of PHP, so the runtime does not
	 * depend on the optional mbstring extension (ADR-0001).
	 *
	 * @param string $label Label.
	 * @throws RegistryException When empty, too long or not valid UTF-8.
	 */
	public static function label( string $label ): void {
		if ( '' === trim( $label ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_label' );
		}

		// Returns false for invalid UTF-8 under the u modifier.
		$characters = preg_match_all( '/./su', $label );
		if ( false === $characters || $characters > self::MAX_LABEL_CHARACTERS ) {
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
	 * Asserts a non-empty list of unique value types without the output-only `json_number`
	 * (ADR-0010): field types, transformer inputs and operator operands.
	 *
	 * @param array<int|string, mixed> $types Types.
	 * @throws RegistryException When invalid or when `json_number` is listed.
	 */
	public static function data_type_list( array $types ): void {
		self::type_list( $types );

		if ( in_array( ValueType::JSON_NUMBER, $types, true ) ) {
			throw RegistryException::because( 'webhook_craft_json_number_output_only' );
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
