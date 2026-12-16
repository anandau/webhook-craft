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
 * Used for transformer and operator compatibility and for map/filter item schemas. A node
 * is compatible with a transformer when at least one of its possible non-null types is
 * accepted; the remaining cases are checked again at runtime with stable error codes.
 */
final class StaticType {

	/**
	 * Possible types, unique.
	 *
	 * @var list<ValueType>
	 */
	private readonly array $types;

	/**
	 * Constructor.
	 *
	 * @param array                      $types       Possible types.
	 * @param list<FieldDefinition>|null $item_schema Element fields when this is a list with a declared schema.
	 *
	 * @phpstan-param list<ValueType> $types
	 */
	public function __construct( array $types, private readonly ?array $item_schema = null ) {
		$unique = array();
		foreach ( $types as $type ) {
			if ( ! in_array( $type, $unique, true ) ) {
				$unique[] = $type;
			}
		}

		$this->types = $unique;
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
	 * Whether a non-null possible type is accepted, or the type is only null and null is accepted.
	 *
	 * @param array $accepted Accepted types.
	 *
	 * @phpstan-param list<ValueType> $accepted
	 */
	public function compatible_with( array $accepted ): bool {
		$non_null = false;
		foreach ( $this->types as $type ) {
			if ( ValueType::NULL === $type ) {
				continue;
			}

			$non_null = true;
			if ( in_array( $type, $accepted, true ) ) {
				return true;
			}
		}

		return ! $non_null && in_array( ValueType::NULL, $accepted, true );
	}

	/**
	 * This type plus another type.
	 *
	 * @param ValueType $type Additional type.
	 */
	public function with( ValueType $type ): self {
		$types   = $this->types;
		$types[] = $type;

		return new self( $types, $this->item_schema );
	}
}
