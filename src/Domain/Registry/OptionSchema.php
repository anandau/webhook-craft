<?php
/**
 * Option schema subset.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Validation\ValidationError;

/**
 * A deliberately small, closed subset of JSON Schema for trigger and transformer options
 * (ADR-0012).
 *
 * Definitions may only use the keywords listed here; anything else, and any malformed
 * keyword value, is rejected when the definition is created, so an option rule can never be
 * silently ignored. Deliberate differences from JSON Schema:
 *
 * - Objects are **closed by default**: undeclared properties are rejected unless
 *   `additionalProperties` is `true`. A root schema of `{"type":"object"}` allows no options.
 * - `type` is a single name (no type arrays); `integer` is the only numeric type.
 * - Type-specific keywords are only allowed with their type (`minLength` needs `string`).
 * - Keyword values are typed strictly: `null` is never "absent"; counts are non-negative
 *   integers; a minimum may not exceed its maximum; `required` names declared, unique
 *   properties; property names are simple IDs.
 * - `enum` entries are unique scalars and must satisfy the rest of the node; comparison is
 *   type-strict (`1` is not `"1"`).
 * - `default` must satisfy its own node (type, bounds, enum).
 * - String lengths count Unicode code points.
 */
final class OptionSchema {

	private const KEYWORDS = array(
		'type',
		'properties',
		'required',
		'additionalProperties',
		'enum',
		'minLength',
		'maxLength',
		'minimum',
		'maximum',
		'items',
		'minItems',
		'maxItems',
		'description',
		'title',
		'default',
	);

	private const TYPES = array(
		'string'  => ValueType::STRING,
		'integer' => ValueType::INTEGER,
		'boolean' => ValueType::BOOLEAN,
		'object'  => ValueType::OBJECT,
		'array'   => ValueType::LIST,
		'null'    => ValueType::NULL,
	);

	private const MAX_SCHEMA_DEPTH = 8;

	/**
	 * Asserts that a definition's options schema uses only the supported subset.
	 *
	 * @param array<int|string, mixed> $schema Root schema; must be `type: object`.
	 * @throws RegistryException When the schema is unsupported.
	 */
	public static function assert_supported( array $schema ): void {
		if ( 'object' !== ( $schema['type'] ?? null ) ) {
			throw RegistryException::because( 'webhook_craft_unsupported_option_schema' );
		}

		self::assert_node( $schema, 1 );
	}

	/**
	 * Validates a value against a supported schema.
	 *
	 * @param array<int|string, mixed> $schema Schema (already asserted supported).
	 * @param DataValue                $value  Value.
	 * @param Path                     $path   Location of the value.
	 * @param int                      $limit  Maximum number of errors to collect; checking stops once it is reached.
	 * @return list<ValidationError>
	 */
	public static function validate( array $schema, DataValue $value, Path $path, int $limit = PHP_INT_MAX ): array {
		$errors = array();
		self::check( $schema, $value, $path, $errors, max( 1, $limit ) );

		return $errors;
	}

	/**
	 * Adds an error unless the limit is reached.
	 *
	 * @param array           $errors Collected errors.
	 * @param int             $limit  Maximum number of errors.
	 * @param ValidationError $error  Error.
	 *
	 * @phpstan-param list<ValidationError> $errors
	 */
	private static function add( array &$errors, int $limit, ValidationError $error ): void {
		if ( count( $errors ) < $limit ) {
			$errors[] = $error;
		}
	}

	/**
	 * Recursively asserts one schema node. Every keyword present must have a value of the
	 * right type; `null` is never treated as "absent".
	 *
	 * @param mixed $schema Schema node.
	 * @param int   $depth  Depth.
	 * @throws RegistryException When unsupported or malformed.
	 */
	private static function assert_node( mixed $schema, int $depth ): void {
		// A schema node is a keyword map; the empty map `{}` accepts any value.
		if ( ! is_array( $schema ) || $depth > self::MAX_SCHEMA_DEPTH || ( array() !== $schema && array_is_list( $schema ) ) ) {
			throw self::unsupported();
		}

		foreach ( array_keys( $schema ) as $keyword ) {
			if ( ! is_string( $keyword ) || ! in_array( $keyword, self::KEYWORDS, true ) ) {
				throw self::unsupported();
			}
		}

		$type = null;
		if ( array_key_exists( 'type', $schema ) ) {
			$type = $schema['type'];
			if ( ! is_string( $type ) || ! isset( self::TYPES[ $type ] ) ) {
				throw self::unsupported();
			}
		}

		self::assert_keywords_for( $schema, array( 'properties', 'required', 'additionalProperties' ), 'object' === $type );
		self::assert_keywords_for( $schema, array( 'minLength', 'maxLength' ), 'string' === $type );
		self::assert_keywords_for( $schema, array( 'minimum', 'maximum' ), 'integer' === $type );
		self::assert_keywords_for( $schema, array( 'items', 'minItems', 'maxItems' ), 'array' === $type );

		self::assert_bounds( $schema, 'minLength', 'maxLength', true );
		self::assert_bounds( $schema, 'minItems', 'maxItems', true );
		self::assert_bounds( $schema, 'minimum', 'maximum', false );

		foreach ( array( 'description', 'title' ) as $keyword ) {
			if ( array_key_exists( $keyword, $schema ) && ! is_string( $schema[ $keyword ] ) ) {
				throw self::unsupported();
			}
		}

		if ( array_key_exists( 'additionalProperties', $schema ) && ! is_bool( $schema['additionalProperties'] ) ) {
			throw self::unsupported();
		}

		$properties = array();
		if ( array_key_exists( 'properties', $schema ) ) {
			$properties = $schema['properties'];
			if ( ! is_array( $properties ) || ( array() !== $properties && array_is_list( $properties ) ) ) {
				throw self::unsupported();
			}

			foreach ( $properties as $name => $property ) {
				if ( ! is_string( $name ) || ! StableId::is_simple( $name ) ) {
					throw self::unsupported();
				}
				self::assert_node( $property, $depth + 1 );
			}
		}

		if ( array_key_exists( 'required', $schema ) ) {
			$required = $schema['required'];
			if ( ! is_array( $required ) || ! array_is_list( $required ) ) {
				throw self::unsupported();
			}

			$seen = array();
			foreach ( $required as $name ) {
				if ( ! is_string( $name ) || ! isset( $properties[ $name ] ) || isset( $seen[ $name ] ) ) {
					throw self::unsupported();
				}
				$seen[ $name ] = true;
			}
		}

		if ( array_key_exists( 'items', $schema ) ) {
			self::assert_node( $schema['items'], $depth + 1 );
		}

		if ( array_key_exists( 'enum', $schema ) ) {
			self::assert_enum( $schema );
		}

		if ( array_key_exists( 'default', $schema ) ) {
			// A default must itself satisfy the declaration it belongs to.
			$default = self::to_data_value( $schema['default'], 1 );
			if ( null === $default || array() !== self::validate( $schema, $default, Path::root() ) ) {
				throw self::unsupported();
			}
		}
	}

	/**
	 * Asserts an enum: a non-empty list of unique scalars, each valid under the rest of the node.
	 *
	 * @param array<int|string, mixed> $schema Schema node with an `enum`.
	 * @throws RegistryException When malformed or contradictory.
	 */
	private static function assert_enum( array $schema ): void {
		$allowed = $schema['enum'];
		if ( ! is_array( $allowed ) || array() === $allowed || ! array_is_list( $allowed ) ) {
			throw self::unsupported();
		}

		$rest = $schema;
		unset( $rest['enum'], $rest['default'] );

		foreach ( $allowed as $index => $candidate ) {
			if ( null !== $candidate && ! is_string( $candidate ) && ! is_int( $candidate ) && ! is_bool( $candidate ) ) {
				throw self::unsupported();
			}

			if ( in_array( $candidate, array_slice( $allowed, 0, $index ), true ) ) {
				throw self::unsupported();
			}

			$value = self::to_data_value( $candidate, 1 );
			if ( null === $value || array() !== self::validate( $rest, $value, Path::root() ) ) {
				throw self::unsupported();
			}
		}
	}

	/**
	 * Asserts an optional integer bound pair: integers, non-negative where required, and
	 * minimum not above maximum.
	 *
	 * @param array<int|string, mixed> $schema       Schema node.
	 * @param string                   $min_keyword  Lower bound keyword.
	 * @param string                   $max_keyword  Upper bound keyword.
	 * @param bool                     $non_negative Whether the bounds are counts.
	 * @throws RegistryException When malformed or contradictory.
	 */
	private static function assert_bounds( array $schema, string $min_keyword, string $max_keyword, bool $non_negative ): void {
		foreach ( array( $min_keyword, $max_keyword ) as $keyword ) {
			if ( array_key_exists( $keyword, $schema )
				&& ( ! is_int( $schema[ $keyword ] ) || ( $non_negative && $schema[ $keyword ] < 0 ) ) ) {
				throw self::unsupported();
			}
		}

		if ( isset( $schema[ $min_keyword ], $schema[ $max_keyword ] ) && $schema[ $min_keyword ] > $schema[ $max_keyword ] ) {
			throw self::unsupported();
		}
	}

	/**
	 * Converts a PHP schema literal (enum entry or default) to a DataValue; floats and other
	 * non-JSON values are not convertible.
	 *
	 * @param mixed $literal Literal.
	 * @param int   $depth   Depth.
	 */
	private static function to_data_value( mixed $literal, int $depth ): ?DataValue {
		if ( $depth > self::MAX_SCHEMA_DEPTH ) {
			return null;
		}

		if ( null === $literal ) {
			return DataValue::null();
		}

		if ( is_bool( $literal ) ) {
			return DataValue::boolean( $literal );
		}

		if ( is_int( $literal ) ) {
			return DataValue::integer( $literal );
		}

		if ( is_string( $literal ) ) {
			return DataValue::string( $literal );
		}

		if ( ! is_array( $literal ) ) {
			return null;
		}

		$is_list = array_is_list( $literal );
		$members = array();
		foreach ( $literal as $key => $member ) {
			$converted = self::to_data_value( $member, $depth + 1 );
			if ( null === $converted ) {
				return null;
			}
			$members[] = array( (string) $key, $converted );
		}

		if ( $is_list ) {
			return DataValue::list_of( array_column( $members, 1 ) );
		}

		return DataValue::object_from_entries( $members );
	}

	/**
	 * The rejection for an unsupported or malformed schema.
	 */
	private static function unsupported(): RegistryException {
		return RegistryException::because( 'webhook_craft_unsupported_option_schema' );
	}

	/**
	 * Rejects type-specific keywords used on another type.
	 *
	 * @param array<int|string, mixed> $schema   Schema node.
	 * @param array                    $keywords Keywords.
	 * @param bool                     $allowed  Whether they are allowed here.
	 * @throws RegistryException When a keyword is misplaced.
	 *
	 * @phpstan-param list<string> $keywords
	 */
	private static function assert_keywords_for( array $schema, array $keywords, bool $allowed ): void {
		if ( $allowed ) {
			return;
		}

		foreach ( $keywords as $keyword ) {
			if ( array_key_exists( $keyword, $schema ) ) {
				throw RegistryException::because( 'webhook_craft_unsupported_option_schema' );
			}
		}
	}

	/**
	 * Recursively validates a value.
	 *
	 * @param array<int|string, mixed> $schema Schema node.
	 * @param DataValue                $value  Value.
	 * @param Path                     $path   Location.
	 * @param array                    $errors Collected errors.
	 * @param int                      $limit  Maximum number of errors.
	 *
	 * @phpstan-param list<ValidationError> $errors
	 */
	private static function check( array $schema, DataValue $value, Path $path, array &$errors, int $limit ): void {
		if ( count( $errors ) >= $limit ) {
			return;
		}

		$type = $schema['type'] ?? null;

		if ( is_string( $type ) && isset( self::TYPES[ $type ] ) && $value->type() !== self::TYPES[ $type ] ) {
			self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_invalid_type', $path->to_pointer() ) );

			return;
		}

		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! self::in_enum( $value, $schema['enum'] ) ) {
			self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_not_allowed', $path->to_pointer() ) );

			return;
		}

		$raw = $value->raw();

		if ( is_string( $raw ) && ValueType::STRING === $value->type() ) {
			$length = preg_match_all( '/./su', $raw );
			if ( false === $length
				|| ( isset( $schema['minLength'] ) && $length < $schema['minLength'] )
				|| ( isset( $schema['maxLength'] ) && $length > $schema['maxLength'] ) ) {
				self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_out_of_range', $path->to_pointer() ) );
			}

			return;
		}

		if ( is_int( $raw ) ) {
			if ( ( isset( $schema['minimum'] ) && $raw < $schema['minimum'] )
				|| ( isset( $schema['maximum'] ) && $raw > $schema['maximum'] ) ) {
				self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_out_of_range', $path->to_pointer() ) );
			}

			return;
		}

		if ( ValueType::LIST === $value->type() ) {
			$items = $value->list_items();
			$count = count( $items );
			if ( ( isset( $schema['minItems'] ) && $count < $schema['minItems'] )
				|| ( isset( $schema['maxItems'] ) && $count > $schema['maxItems'] ) ) {
				self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_out_of_range', $path->to_pointer() ) );

				return;
			}

			if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
				foreach ( $items as $index => $item ) {
					if ( count( $errors ) >= $limit ) {
						return;
					}

					self::check( $schema['items'], $item, $path->with( $index ), $errors, $limit );
				}
			}

			return;
		}

		if ( ValueType::OBJECT === $value->type() && 'object' === $type ) {
			self::check_object( $schema, $value, $path, $errors, $limit );
		}
	}

	/**
	 * Validates an object: closed by default, required members, declared member schemas.
	 *
	 * @param array<int|string, mixed> $schema Schema node.
	 * @param DataValue                $value  Object value.
	 * @param Path                     $path   Location.
	 * @param array                    $errors Collected errors.
	 * @param int                      $limit  Maximum number of errors.
	 *
	 * @phpstan-param list<ValidationError> $errors
	 */
	private static function check_object( array $schema, DataValue $value, Path $path, array &$errors, int $limit ): void {
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		$open       = true === ( $schema['additionalProperties'] ?? false );

		foreach ( $value->object_entries() as $entry ) {
			if ( count( $errors ) >= $limit ) {
				return;
			}

			$key = $entry[0];
			if ( ! StableId::is_simple( $key ) || ! isset( $properties[ $key ] ) ) {
				if ( ! $open ) {
					self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_unknown', $path->with( $key )->to_pointer() ) );
				}
				continue;
			}

			$property = $properties[ $key ];
			if ( is_array( $property ) ) {
				self::check( $property, $entry[1], $path->with( $key ), $errors, $limit );
			}
		}

		$required = isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array();
		foreach ( $required as $name ) {
			if ( count( $errors ) >= $limit ) {
				return;
			}

			if ( is_string( $name ) && $value->object_get( $name )->is_missing() ) {
				self::add( $errors, $limit, new ValidationError( 'webhook_craft_option_required', $path->with( $name )->to_pointer() ) );
			}
		}
	}

	/**
	 * Whether a value strictly equals one enum entry (type and value).
	 *
	 * @param DataValue         $value   Value.
	 * @param array<int, mixed> $allowed Allowed scalars.
	 */
	private static function in_enum( DataValue $value, array $allowed ): bool {
		if ( $value->is_container() ) {
			return false;
		}

		$raw = $value->raw();
		foreach ( $allowed as $candidate ) {
			$same_kind = ( null === $candidate && ValueType::NULL === $value->type() )
				|| ( is_string( $candidate ) && ValueType::STRING === $value->type() )
				|| ( is_int( $candidate ) && ValueType::INTEGER === $value->type() )
				|| ( is_bool( $candidate ) && ValueType::BOOLEAN === $value->type() );

			if ( $same_kind && $candidate === $raw ) {
				return true;
			}
		}

		return false;
	}
}
