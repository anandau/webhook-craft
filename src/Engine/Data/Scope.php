<?php
/**
 * Evaluation scope.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use LogicException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Where a reference is evaluated: the root scope, or the element of a map/filter.
 *
 * Root fields are available everywhere. `item`, `item.*` and `index` refer to the innermost
 * map/filter element only. An element scope carries the declared element type and schema of
 * the source list and the source's sensitivity, which the element inherits (ADR-0012).
 */
final class Scope {

	/**
	 * Constructor.
	 *
	 * @param DataValue|null             $item        Current element, or null at root.
	 * @param int|null                   $index       Current index, or null at root.
	 * @param ValueType|null             $item_type   Declared element type, or null when unknown.
	 * @param list<FieldDefinition>|null $item_schema Declared element fields, or null.
	 * @param Sensitivity                $sensitivity Sensitivity of the source collection.
	 */
	private function __construct(
		private readonly ?DataValue $item,
		private readonly ?int $index,
		private readonly ?ValueType $item_type,
		private readonly ?array $item_schema,
		private readonly Sensitivity $sensitivity
	) {
	}

	/**
	 * Root scope.
	 */
	public static function root(): self {
		return new self( null, null, null, null, Sensitivity::STANDARD );
	}

	/**
	 * Element scope.
	 *
	 * @param DataValue                  $item        Element.
	 * @param int                        $index       Zero-based index.
	 * @param ValueType|null             $item_type   Declared element type, or null when unknown.
	 * @param list<FieldDefinition>|null $item_schema Declared element fields (implies OBJECT), or null.
	 * @param Sensitivity                $sensitivity Sensitivity of the source collection.
	 */
	public static function element( DataValue $item, int $index, ?ValueType $item_type, ?array $item_schema, Sensitivity $sensitivity ): self {
		return new self( $item, $index, null !== $item_schema ? ValueType::OBJECT : $item_type, $item_schema, $sensitivity );
	}

	/**
	 * Whether this is an element scope.
	 */
	public function is_element(): bool {
		return null !== $this->item;
	}

	/**
	 * Current element.
	 *
	 * @throws LogicException At root.
	 */
	public function item(): DataValue {
		if ( null === $this->item ) {
			throw new LogicException( 'webhook_craft_not_an_element_scope' );
		}

		return $this->item;
	}

	/**
	 * Current index.
	 *
	 * @throws LogicException At root.
	 */
	public function index(): int {
		if ( null === $this->index ) {
			throw new LogicException( 'webhook_craft_not_an_element_scope' );
		}

		return $this->index;
	}

	/**
	 * Declared element type, or null when unknown.
	 */
	public function item_type(): ?ValueType {
		return $this->item_type;
	}

	/**
	 * Whether the element fields are declared.
	 */
	public function has_item_schema(): bool {
		return null !== $this->item_schema;
	}

	/**
	 * Declared element fields, or null when not declared.
	 *
	 * @return list<FieldDefinition>|null
	 */
	public function item_schema(): ?array {
		return $this->item_schema;
	}

	/**
	 * Declared element field, if any.
	 *
	 * @param string $field_id Item field ID.
	 */
	public function item_field( string $field_id ): ?FieldDefinition {
		foreach ( $this->item_schema ?? array() as $field ) {
			if ( $field->id() === $field_id ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Sensitivity of the source collection, inherited by its elements.
	 */
	public function sensitivity(): Sensitivity {
		return $this->sensitivity;
	}
}
