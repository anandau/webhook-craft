<?php
/**
 * Element scope at validation time.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;

/**
 * Marks that validation is inside a map body or filter condition, with the element fields
 * when the source list declares them.
 */
final class ElementScope {

	/**
	 * Constructor.
	 *
	 * @param list<FieldDefinition>|null $item_schema Element fields, or null when unknown.
	 */
	public function __construct( public readonly ?array $item_schema ) {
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
