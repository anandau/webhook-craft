<?php
/**
 * Data provider definition.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;

/**
 * Describes a data provider and the root fields it exposes (ARCHITECTURE.md §6.2).
 *
 * Every root field ID must start with the provider ID followed by a dot, so `order.*`
 * fields cannot be shadowed by an unrelated provider. Field IDs are unique.
 */
final class ProviderDefinition implements DefinitionInterface {

	/**
	 * Root fields.
	 *
	 * @var list<FieldDefinition>
	 */
	private array $fields;

	/**
	 * Constructor.
	 *
	 * @param string                $id      Stable provider ID, e.g. `order` (single segment).
	 * @param string                $label   Translated label.
	 * @param array                 $fields  Root fields.
	 * @param int                   $version Implementation version.
	 * @throws RegistryException When invalid.
	 *
	 * @phpstan-param list<FieldDefinition> $fields
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		array $fields,
		private readonly int $version = 1
	) {
		DefinitionGuard::simple_id( $id );
		DefinitionGuard::label( $label );
		DefinitionGuard::version( $version );

		if ( ! array_is_list( $fields ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_field_list' );
		}

		$seen = array();
		foreach ( $fields as $field ) {
			if ( ! $field instanceof FieldDefinition || ! str_starts_with( $field->id(), $id . '.' ) ) {
				throw RegistryException::because( 'webhook_craft_field_outside_provider' );
			}

			if ( isset( $seen[ $field->id() ] ) ) {
				throw RegistryException::because( 'webhook_craft_duplicate_field_id' );
			}
			$seen[ $field->id() ] = true;
		}

		$this->fields = $fields;
	}

	/**
	 * Stable ID.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Root fields.
	 *
	 * @return list<FieldDefinition>
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * Catalog projection.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'      => $this->id,
			'label'   => $this->label,
			'version' => $this->version,
			'fields'  => array_map( static fn ( FieldDefinition $field ): array => $field->to_array(), $this->fields ),
		);
	}
}
