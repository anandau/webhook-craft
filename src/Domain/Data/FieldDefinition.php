<?php
/**
 * Field definition.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

use WPVibes\WebhookCraft\Domain\Registry\DefinitionGuard;
use WPVibes\WebhookCraft\Domain\Registry\DefinitionInterface;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\StableId;

/**
 * A typed catalog field (ARCHITECTURE.md §5, §6.2).
 *
 * Root fields use namespaced IDs (`order.billing.phone`). Fields of a collection item
 * schema use single-segment IDs (`name`, `quantity`) and are referenced as `item.<id>`
 * inside map/filter scopes. Only lists may declare an element type: an item schema for lists
 * of objects, or a scalar item type (`item_type`) for lists such as tags, referenced as the
 * bare `item` (ADR-0012). Elements must match the declared type exactly; null elements are
 * not part of the v1 contract. A list without either declaration has unknown elements.
 */
final class FieldDefinition implements DefinitionInterface {

	/**
	 * Longest item field ID that is still addressable as `item.<id>` (StableId::MAX_LENGTH).
	 */
	public const MAX_ITEM_FIELD_ID_LENGTH = StableId::MAX_LENGTH - 5;

	/**
	 * Item schema for lists of objects.
	 *
	 * @var list<FieldDefinition>|null
	 */
	private ?array $item_schema;

	/**
	 * Declared element type of a list, or null when not declared.
	 *
	 * @var ValueType|null
	 */
	private ?ValueType $item_type;

	/**
	 * Highest sensitivity of this field and every field nested in its item schema.
	 *
	 * @var Sensitivity
	 */
	private Sensitivity $contained_sensitivity;

	/**
	 * Constructor.
	 *
	 * @param string                     $id          Stable field ID.
	 * @param string                     $label       Translated label.
	 * @param ValueType                  $type        Value type.
	 * @param bool                       $nullable    Whether explicit null is a legitimate value.
	 * @param Sensitivity                $sensitivity Sensitivity classification.
	 * @param string                     $description Machine-stable description.
	 * @param list<FieldDefinition>|null $item_schema Item fields when the type is a list of objects.
	 * @param ValueType|null             $item_type   Element type when the type is a list; OBJECT is implied by an item schema.
	 * @throws RegistryException When invalid.
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		private readonly ValueType $type,
		private readonly bool $nullable,
		private readonly Sensitivity $sensitivity,
		private readonly string $description = '',
		?array $item_schema = null,
		?ValueType $item_type = null
	) {
		if ( ! StableId::is_namespaced( $id ) && ! StableId::is_simple( $id ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_stable_id' );
		}

		DefinitionGuard::label( $label );

		if ( ValueType::JSON_NUMBER === $type || ValueType::JSON_NUMBER === $item_type ) {
			throw RegistryException::because( 'webhook_craft_json_number_output_only' );
		}

		if ( null !== $item_schema ) {
			if ( ValueType::LIST !== $type ) {
				throw RegistryException::because( 'webhook_craft_item_schema_requires_list' );
			}

			// A fresh list holding the entries by value: references in the caller's array
			// cannot change the schema (or its sensitivity) after it is checked. An empty
			// schema stays an empty list, distinct from null.
			$item_schema = self::checked_item_schema( $item_schema );
		}

		if ( null !== $item_type ) {
			if ( ValueType::LIST !== $type || ValueType::NULL === $item_type ) {
				throw RegistryException::because( 'webhook_craft_invalid_item_type' );
			}

			if ( null !== $item_schema && ValueType::OBJECT !== $item_type ) {
				throw RegistryException::because( 'webhook_craft_invalid_item_type' );
			}
		}

		$this->item_schema = $item_schema;
		$this->item_type   = null !== $item_schema ? ValueType::OBJECT : $item_type;

		$this->contained_sensitivity = self::highest_sensitivity( $sensitivity, $item_schema );
	}

	/**
	 * Highest sensitivity of a set of item fields, including their nested schemas, and a base.
	 *
	 * A whole value (a list, an element, an object) is as sensitive as the most sensitive
	 * field it may contain, so reading it whole never underclassifies a personal member.
	 *
	 * @param Sensitivity                $base   Starting classification.
	 * @param list<FieldDefinition>|null $fields Item fields, or null.
	 */
	public static function highest_sensitivity( Sensitivity $base, ?array $fields ): Sensitivity {
		$highest = $base;
		foreach ( $fields ?? array() as $field ) {
			$highest = Sensitivity::highest( $highest, $field->contained_sensitivity() );
		}

		return $highest;
	}

	/**
	 * Stable ID.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Value type.
	 */
	public function type(): ValueType {
		return $this->type;
	}

	/**
	 * Whether explicit null is legitimate.
	 */
	public function is_nullable(): bool {
		return $this->nullable;
	}

	/**
	 * Sensitivity.
	 */
	public function sensitivity(): Sensitivity {
		return $this->sensitivity;
	}

	/**
	 * Highest sensitivity of this field and any field nested in its item schema. Used when the
	 * whole value is read (ADR-0012).
	 */
	public function contained_sensitivity(): Sensitivity {
		return $this->contained_sensitivity;
	}

	/**
	 * Item schema, if any.
	 *
	 * @return list<FieldDefinition>|null
	 */
	public function item_schema(): ?array {
		return $this->item_schema;
	}

	/**
	 * Declared element type of a list (OBJECT when an item schema is declared), or null.
	 */
	public function item_type(): ?ValueType {
		return $this->item_type;
	}

	/**
	 * Catalog projection.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$data = array(
			'id'          => $this->id,
			'label'       => $this->label,
			'type'        => $this->type->value,
			'nullable'    => $this->nullable,
			'sensitivity' => $this->sensitivity->value,
			'description' => $this->description,
		);

		if ( null !== $this->item_type ) {
			$data['item_type'] = $this->item_type->value;
		}

		if ( null !== $this->item_schema ) {
			$data['item_schema'] = array_map(
				static fn ( FieldDefinition $field ): array => $field->to_array(),
				$this->item_schema
			);
		}

		return $data;
	}

	/**
	 * Validates an item schema and returns a fresh list holding its entries by value.
	 *
	 * @param array<int|string, mixed> $fields Fields.
	 * @return list<FieldDefinition>
	 * @throws RegistryException When invalid.
	 */
	private static function checked_item_schema( array $fields ): array {
		if ( ! array_is_list( $fields ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_item_schema' );
		}

		$copy = array();
		$seen = array();
		foreach ( $fields as $field ) {
			if ( ! $field instanceof self || ! StableId::is_simple( $field->id() ) ) {
				throw RegistryException::because( 'webhook_craft_invalid_item_schema' );
			}

			// Item fields are referenced as `item.<id>`, which must fit the reference limit.
			if ( strlen( $field->id() ) > self::MAX_ITEM_FIELD_ID_LENGTH ) {
				throw RegistryException::because( 'webhook_craft_invalid_item_schema' );
			}

			if ( isset( $seen[ $field->id() ] ) ) {
				throw RegistryException::because( 'webhook_craft_duplicate_field_id' );
			}

			$seen[ $field->id() ] = true;
			$copy[]               = $field;
		}

		return $copy;
	}
}
