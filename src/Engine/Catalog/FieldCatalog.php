<?php
/**
 * Field catalog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Catalog;

use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;

/**
 * Index of every registered root field and the provider that owns it.
 *
 * Field IDs are unique across providers. Provider IDs `item` and `index` are reserved for
 * scoped references.
 */
final class FieldCatalog {

	public const RESERVED_PROVIDER_IDS = array( 'item', 'index' );

	/**
	 * Fields by ID.
	 *
	 * @var array<string, FieldDefinition>
	 */
	private array $fields = array();

	/**
	 * Owning provider by field ID.
	 *
	 * @var array<string, DataProviderInterface>
	 */
	private array $providers = array();

	/**
	 * Constructor.
	 *
	 * @param Registry $providers Frozen provider registry.
	 * @throws RegistryException When a provider ID is reserved or a field ID repeats.
	 *
	 * @phpstan-param Registry<DataProviderInterface> $providers
	 */
	public function __construct( Registry $providers ) {
		foreach ( $providers->all() as $provider ) {
			$definition = $provider->definition();

			if ( in_array( $definition->id(), self::RESERVED_PROVIDER_IDS, true ) ) {
				throw RegistryException::because( 'webhook_craft_reserved_provider_id' );
			}

			foreach ( $definition->fields() as $field ) {
				if ( isset( $this->fields[ $field->id() ] ) ) {
					throw RegistryException::because( 'webhook_craft_duplicate_field_id' );
				}

				$this->fields[ $field->id() ]    = $field;
				$this->providers[ $field->id() ] = $provider;
			}
		}
	}

	/**
	 * Field definition, if registered.
	 *
	 * @param string $field_id Field ID.
	 */
	public function field( string $field_id ): ?FieldDefinition {
		return $this->fields[ $field_id ] ?? null;
	}

	/**
	 * Owning provider, if registered.
	 *
	 * @param string $field_id Field ID.
	 */
	public function provider( string $field_id ): ?DataProviderInterface {
		return $this->providers[ $field_id ] ?? null;
	}
}
