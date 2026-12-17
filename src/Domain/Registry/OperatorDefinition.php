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
 * Describes a condition operator (ARCHITECTURE.md §9, ADR-0012): accepted left operand types,
 * accepted right operand types and how the two relate. Unary operators use
 * `OperandRelation::NONE` and declare no right types.
 */
final class OperatorDefinition implements DefinitionInterface {

	/**
	 * Accepted left operand types.
	 *
	 * @var list<ValueType>
	 */
	private readonly array $left_types;

	/**
	 * Accepted right operand types; empty for unary operators.
	 *
	 * @var list<ValueType>
	 */
	private readonly array $right_types;

	/**
	 * Constructor.
	 *
	 * @param string          $id          Stable single-segment ID, e.g. `not_equals`.
	 * @param string          $label       Translated label.
	 * @param array           $left_types  Accepted left operand types.
	 * @param OperandRelation $relation    Relation between the operands.
	 * @param array           $right_types Accepted right operand types; empty when unary.
	 * @param int             $version     Implementation version.
	 * @throws RegistryException When invalid or inconsistent.
	 *
	 * @phpstan-param list<ValueType> $left_types
	 * @phpstan-param list<ValueType> $right_types
	 */
	public function __construct(
		private readonly string $id,
		private readonly string $label,
		array $left_types,
		private readonly OperandRelation $relation,
		array $right_types = array(),
		private readonly int $version = 1
	) {
		DefinitionGuard::simple_id( $id );
		DefinitionGuard::label( $label );
		DefinitionGuard::data_type_list( $left_types );
		DefinitionGuard::version( $version );

		if ( OperandRelation::NONE === $relation ) {
			if ( array() !== $right_types ) {
				throw RegistryException::because( 'webhook_craft_invalid_operand_contract' );
			}
		} else {
			DefinitionGuard::data_type_list( $right_types );

			if ( OperandRelation::ELEMENT_OF === $relation && array( ValueType::LIST ) !== $right_types ) {
				throw RegistryException::because( 'webhook_craft_invalid_operand_contract' );
			}

			// SAME_TYPE needs at least one type that both sides accept, or no rule could pass.
			if ( OperandRelation::SAME_TYPE === $relation && array() === array_intersect( array_map( static fn ( ValueType $type ): string => $type->value, $left_types ), array_map( static fn ( ValueType $type ): string => $type->value, $right_types ) ) ) {
				throw RegistryException::because( 'webhook_craft_invalid_operand_contract' );
			}
		}

		$this->left_types  = $left_types;
		$this->right_types = $right_types;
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
		return OperandRelation::NONE !== $this->relation;
	}

	/**
	 * Relation between the operands.
	 */
	public function relation(): OperandRelation {
		return $this->relation;
	}

	/**
	 * Accepted left operand types.
	 *
	 * @return list<ValueType>
	 */
	public function left_types(): array {
		return $this->left_types;
	}

	/**
	 * Accepted right operand types; empty for unary operators.
	 *
	 * @return list<ValueType>
	 */
	public function right_types(): array {
		return $this->right_types;
	}

	/**
	 * Catalog projection.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'label'       => $this->label,
			'left_types'  => DefinitionGuard::type_names( $this->left_types ),
			'relation'    => $this->relation->value,
			'right_types' => DefinitionGuard::type_names( $this->right_types ),
			'version'     => $this->version,
		);
	}
}
