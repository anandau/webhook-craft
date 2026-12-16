<?php
/**
 * Condition operator definition.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * Describes a condition operator (ARCHITECTURE.md §9). Unary operators such as `exists`
 * declare `requiresRight = false`.
 */
final class OperatorDefinition implements DefinitionInterface {

	/**
	 * Constructor.
	 *
	 * @param string $id             Stable single-segment ID, e.g. `not_equals`.
	 * @param string $label          Translated label.
	 * @param array  $operand_types  Accepted left operand types.
	 * @param bool   $requires_right Whether a right operand is required.
	 * @param int    $version        Implementation version.
	 * @throws RegistryException When invalid.
	 *
	 * @phpstan-param list<ValueType> $operand_types
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		private readonly array $operand_types,
		private readonly bool $requires_right,
		private readonly int $version = 1
	) {
		DefinitionGuard::simple_id( $id );
		DefinitionGuard::label( $label );
		DefinitionGuard::type_list( $operand_types );
		DefinitionGuard::version( $version );
	}

	/**
	 * Stable ID.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Whether a right operand is required.
	 */
	public function requires_right(): bool {
		return $this->requires_right;
	}

	/**
	 * Accepted left operand types.
	 *
	 * @return list<ValueType>
	 */
	public function operand_types(): array {
		return $this->operand_types;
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
			'operand_types'  => DefinitionGuard::type_names( $this->operand_types ),
			'requires_right' => $this->requires_right,
			'version'        => $this->version,
		);
	}
}
