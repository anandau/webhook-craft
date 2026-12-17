<?php
/**
 * Static type.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * The set of value types a node can produce, inferred at validation time (ADR-0012).
 *
 * For lists it may also know the possible element types and, for lists of objects, the
 * declared element fields. Used for transformer and operator compatibility and for
 * map/filter element scopes.
 */
final class StaticType {

	/**
	 * Possible types, unique.
	 *
	 * @var list<ValueType>
	 */
	private readonly array $types;

	/**
	 * Possible element types of a list, or null when unknown.
	 *
	 * @var list<ValueType>|null
	 */
	private readonly ?array $element_types;

	/**
	 * Constructor.
	 *
	 * @param array                      $types         Possible types.
	 * @param list<FieldDefinition>|null $item_schema   Element fields of a list of objects.
	 * @param list<ValueType>|null       $element_types Possible element types; OBJECT is implied by an item schema.
	 * @param bool                       $json_number   Whether the value may contain an output-only `json_number` at any depth.
	 *
	 * @phpstan-param list<ValueType> $types
	 */
	public function __construct( array $types, private readonly ?array $item_schema = null, ?array $element_types = null, private readonly bool $json_number = false ) {
		$this->types         = self::unique( $types );
		$this->element_types = null !== $item_schema ? array( ValueType::OBJECT ) : ( null === $element_types ? null : self::unique( $element_types ) );
	}

	/**
	 * A single type.
	 *
	 * @param ValueType $type Type.
	 */
	public static function of( ValueType $type ): self {
		return new self( array( $type ) );
	}

	/**
	 * Static type of a declared field: its type, null when nullable, and element information.
	 *
	 * @param FieldDefinition $field Field.
	 */
	public static function of_field( FieldDefinition $field ): self {
		$types = array( $field->type() );
		if ( $field->is_nullable() ) {
			$types[] = ValueType::NULL;
		}

		$item_type = $field->item_type();

		return new self( $types, $field->item_schema(), null === $item_type ? null : array( $item_type ) );
	}

	/**
	 * Possible types.
	 *
	 * @return list<ValueType>
	 */
	public function types(): array {
		return $this->types;
	}

	/**
	 * Element fields of a list with a declared schema.
	 *
	 * @return list<FieldDefinition>|null
	 */
	public function item_schema(): ?array {
		return $this->item_schema;
	}

	/**
	 * Possible element types of a list, or null when unknown.
	 *
	 * @return list<ValueType>|null
	 */
	public function element_types(): ?array {
		return $this->element_types;
	}

	/**
	 * Whether the value may be, or contain at any depth, an output-only `json_number`.
	 *
	 * Such a value can only be written into the payload body (ADR-0010, ADR-0013 §5).
	 */
	public function holds_json_number(): bool {
		return $this->json_number
			|| $this->may_be( ValueType::JSON_NUMBER )
			|| in_array( ValueType::JSON_NUMBER, $this->element_types ?? array(), true );
	}

	/**
	 * Whether the type may be this type.
	 *
	 * @param ValueType $type Type.
	 */
	public function may_be( ValueType $type ): bool {
		return in_array( $type, $this->types, true );
	}

	/**
	 * Whether every possible type is one of these.
	 *
	 * @param array $types Types.
	 *
	 * @phpstan-param list<ValueType> $types
	 */
	public function only( array $types ): bool {
		foreach ( $this->types as $type ) {
			if ( ! in_array( $type, $types, true ) ) {
				return false;
			}
		}

		return array() !== $this->types;
	}

	/**
	 * Classifies this type against accepted types: ALWAYS when every possible type is
	 * accepted, RUNTIME when only some are, NEVER when none is.
	 *
	 * @param array $accepted Accepted types.
	 *
	 * @phpstan-param list<ValueType> $accepted
	 */
	public function compatibility( array $accepted ): TypeCompatibility {
		return self::classify( $this->types, $accepted );
	}

	/**
	 * Whether a transform accepting these types can take this type as input (ADR-0012 §5).
	 *
	 * Null alone never makes a step compatible: when any non-null type is possible, one of
	 * them must be accepted; only a null-only input relies on null being accepted. Any other
	 * mismatch that remains possible is a runtime type error, never a coercion.
	 *
	 * @param array $accepted Accepted input types.
	 *
	 * @phpstan-param list<ValueType> $accepted
	 */
	public function accepted_as_transform_input( array $accepted ): bool {
		$non_null = array_values( array_filter( $this->types, static fn ( ValueType $type ): bool => ValueType::NULL !== $type ) );

		if ( array() === $non_null ) {
			return in_array( ValueType::NULL, $accepted, true );
		}

		return TypeCompatibility::NEVER !== self::classify( $non_null, $accepted );
	}

	/**
	 * This type plus another type. Element information is unchanged, so this is only for
	 * adding a type that carries no elements (such as NULL); use union() for values.
	 *
	 * @param ValueType $type Additional type.
	 */
	public function with( ValueType $type ): self {
		$types   = $this->types;
		$types[] = $type;

		return new self( $types, $this->item_schema, $this->element_types, $this->json_number );
	}

	/**
	 * The union of this type and another, as when a default value may replace this one.
	 *
	 * Element information is merged from both sides that may be lists: possible element types
	 * are combined (unknown on either side makes them unknown), and an item schema is kept
	 * only when every list alternative guarantees it, that is when the other side cannot be a
	 * list, has no elements, or declares the same schema.
	 *
	 * @param StaticType $other Other type.
	 */
	public function union( StaticType $other ): self {
		$types       = array_merge( $this->types, $other->types );
		$json_number = $this->holds_json_number() || $other->holds_json_number();

		if ( ! $other->may_be( ValueType::LIST ) || array() === $other->element_types ) {
			return new self( $types, $this->item_schema, $this->element_types, $json_number );
		}

		if ( ! $this->may_be( ValueType::LIST ) || array() === $this->element_types ) {
			return new self( $types, $other->item_schema, $other->element_types, $json_number );
		}

		if ( null === $this->element_types || null === $other->element_types ) {
			$elements = null;
		} else {
			$elements = array_merge( $this->element_types, $other->element_types );
		}

		$schema = $this->item_schema === $other->item_schema ? $this->item_schema : null;

		return new self( $types, $schema, $elements, $json_number );
	}

	/**
	 * Classifies possible types against accepted types.
	 *
	 * @param array $possible Possible types.
	 * @param array $accepted Accepted types.
	 *
	 * @phpstan-param list<ValueType> $possible
	 * @phpstan-param list<ValueType> $accepted
	 */
	public static function classify( array $possible, array $accepted ): TypeCompatibility {
		$matched = 0;
		foreach ( $possible as $type ) {
			if ( in_array( $type, $accepted, true ) ) {
				++$matched;
			}
		}

		if ( 0 === $matched ) {
			return TypeCompatibility::NEVER;
		}

		return count( $possible ) === $matched ? TypeCompatibility::ALWAYS : TypeCompatibility::RUNTIME;
	}

	/**
	 * Removes duplicate types, keeping order.
	 *
	 * @param array $types Types.
	 * @return list<ValueType>
	 *
	 * @phpstan-param list<ValueType> $types
	 */
	private static function unique( array $types ): array {
		$unique = array();
		foreach ( $types as $type ) {
			if ( ! in_array( $type, $unique, true ) ) {
				$unique[] = $type;
			}
		}

		return $unique;
	}
}
