<?php
/**
 * Element scope at validation time.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Marks that validation is inside a map body or filter condition, with what is statically
 * known about the elements of the source list: their possible types and, for objects, their
 * declared fields.
 */
final class ElementScope {

	/**
	 * Constructor.
	 *
	 * @param list<ValueType>|null       $element_types Possible element types, or null when unknown.
	 * @param list<FieldDefinition>|null $item_schema   Element fields, or null when not declared.
	 */
	public function __construct(
		public readonly ?array $element_types,
		public readonly ?array $item_schema
	) {
	}

	/**
	 * Declared element field, if any.
	 *
	 * @param string $field_id Item field ID.
	 */
	public function field( string $field_id ): ?FieldDefinition {
		foreach ( $this->item_schema ?? array() as $field ) {
			if ( $field->id() === $field_id ) {
				return $field;
			}
		}

		return null;
	}
}
