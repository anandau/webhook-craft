<?php
/**
 * Trigger definition.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * Describes a trigger: its source integration, the provider scopes it makes available and
 * the JSON Schema of its options (ARCHITECTURE.md §6.1, §21.1).
 */
final class TriggerDefinition implements DefinitionInterface {

	/**
	 * Provider IDs available to flows using this trigger.
	 *
	 * @var list<string>
	 */
	private array $provider_ids;

	/**
	 * Constructor.
	 *
	 * @param string               $id             Stable trigger ID, e.g. `wp.post.published`.
	 * @param string               $label          Translated label.
	 * @param string               $description    Machine-stable description of the event semantics.
	 * @param string               $source         Source integration ID, e.g. `wordpress`.
	 * @param array                $provider_ids   Provider IDs in scope.
	 * @param array<string, mixed> $options_schema JSON Schema for trigger options.
	 * @param int                  $version        Implementation version.
	 * @throws RegistryException When invalid.
	 *
	 * @phpstan-param list<string> $provider_ids
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		private readonly string $description,
		private readonly string $source,
		array $provider_ids,
		private readonly array $options_schema = array( 'type' => 'object' ),
		private readonly int $version = 1
	) {
		DefinitionGuard::namespaced_id( $id );
		DefinitionGuard::label( $label );
		DefinitionGuard::simple_id( $source );
		DefinitionGuard::version( $version );
		OptionSchema::assert_supported( $options_schema );

		if ( ! array_is_list( $provider_ids ) || count( $provider_ids ) !== count( array_unique( $provider_ids ) ) ) {
			throw RegistryException::because( 'webhook_craft_invalid_provider_list' );
		}

		foreach ( $provider_ids as $provider_id ) {
			if ( ! is_string( $provider_id ) ) {
				throw RegistryException::because( 'webhook_craft_invalid_provider_list' );
			}
			DefinitionGuard::simple_id( $provider_id );
		}

		$this->provider_ids = $provider_ids;
	}

	/**
	 * Stable ID.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Options schema (OptionSchema subset, ADR-0012).
	 *
	 * @return array<string, mixed>
	 */
	public function options_schema(): array {
		return $this->options_schema;
	}

	/**
	 * Provider IDs in scope.
	 *
	 * @return list<string>
	 */
	public function provider_ids(): array {
		return $this->provider_ids;
	}

	/**
	 * Catalog projection.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'             => $this->id,
			'label'          => $this->label,
			'description'    => $this->description,
			'source'         => $this->source,
			'providers'      => $this->provider_ids,
			'options_schema' => $this->options_schema,
			'version'        => $this->version,
		);
	}
}
