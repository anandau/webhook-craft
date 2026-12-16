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

/**
 * Where a reference is evaluated: the root scope, or the element of a map/filter.
 *
 * Root fields are available everywhere. `item.*` and `index` refer to the innermost
 * map/filter element only; outer elements are not addressable (Phase 1 plan, open question 3).
 */
final class Scope {

	/**
	 * Constructor.
	 *
	 * @param DataValue|null             $item        Current element, or null at root.
	 * @param int|null                   $index       Current index, or null at root.
	 * @param list<FieldDefinition>|null $item_schema Declared element fields, or null when unknown.
	 */
	private function __construct(
		private readonly ?DataValue $item,
		private readonly ?int $index,
		private readonly ?array $item_schema
	) {
	}

	/**
	 * Root scope.
	 */
	public static function root(): self {
		return new self( null, null, null );
	}

	/**
	 * Element scope.
	 *
	 * @param DataValue                  $item        Element.
	 * @param int                        $index       Zero-based index.
	 * @param list<FieldDefinition>|null $item_schema Declared element fields, or null when unknown.
	 */
	public static function element( DataValue $item, int $index, ?array $item_schema ): self {
		return new self( $item, $index, $item_schema );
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
	 * Whether the element fields are declared.
	 */
	public function has_item_schema(): bool {
		return null !== $this->item_schema;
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
}
