<?php
/**
 * Transformer definition.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Describes a pure transformer (ARCHITECTURE.md §8): accepted and produced types, options
 * schema, synthetic examples, whether it accepts missing input (e.g. `text.default`) and
 * whether it can return missing for a present input (e.g. `collection.first` on an empty list).
 */
final class TransformerDefinition implements DefinitionInterface {

	/**
	 * Constructor.
	 *
	 * @param string                     $id              Stable ID, e.g. `text.trim`.
	 * @param string                     $label           Translated label.
	 * @param string                     $description     Machine-stable description.
	 * @param string                     $category        Category ID, e.g. `text`.
	 * @param array                      $accepted_types  Accepted input types.
	 * @param array                      $output_types    Possible output types.
	 * @param array<string, mixed>       $options_schema  JSON Schema for options.
	 * @param bool                       $accepts_missing Whether missing input is passed to the transformer.
	 * @param list<array<string, mixed>> $examples        Synthetic examples only.
	 * @param int                        $version         Implementation version.
	 * @param bool                       $returns_missing Whether the transformer can return missing.
	 * @throws RegistryException When invalid.
	 *
	 * @phpstan-param list<ValueType> $accepted_types
	 * @phpstan-param list<ValueType> $output_types
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		private readonly string $description,
		private readonly string $category,
		private readonly array $accepted_types,
		private readonly array $output_types,
		private readonly array $options_schema = array( 'type' => 'object' ),
		private readonly bool $accepts_missing = false,
		private readonly array $examples = array(),
		private readonly int $version = 1,
		private readonly bool $returns_missing = false
	) {
		DefinitionGuard::namespaced_id( $id );
		DefinitionGuard::label( $label );
		DefinitionGuard::simple_id( $category );
		DefinitionGuard::data_type_list( $accepted_types );
		DefinitionGuard::type_list( $output_types );
		DefinitionGuard::version( $version );
		OptionSchema::assert_supported( $options_schema );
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
	 * Accepted input types.
	 *
	 * @return list<ValueType>
	 */
	public function accepted_types(): array {
		return $this->accepted_types;
	}

	/**
	 * Possible output types.
	 *
	 * @return list<ValueType>
	 */
	public function output_types(): array {
		return $this->output_types;
	}

	/**
	 * Whether missing input reaches the transformer instead of the missing-value policy.
	 */
	public function accepts_missing(): bool {
		return $this->accepts_missing;
	}

	/**
	 * Whether the transformer can return missing, even for a present input.
	 */
	public function returns_missing(): bool {
		return $this->returns_missing;
	}

	/**
	 * Catalog projection.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'              => $this->id,
			'label'           => $this->label,
			'description'     => $this->description,
			'category'        => $this->category,
			'accepted_types'  => DefinitionGuard::type_names( $this->accepted_types ),
			'output_types'    => DefinitionGuard::type_names( $this->output_types ),
			'options_schema'  => $this->options_schema,
			'accepts_missing' => $this->accepts_missing,
			'examples'        => $this->examples,
			'version'         => $this->version,
			'returns_missing' => $this->returns_missing,
		);
	}
}
