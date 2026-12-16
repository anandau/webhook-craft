<?php
/**
 * Operand compatibility.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;

/**
 * Static checks of condition operands against an operator's contract (ADR-0012).
 *
 * Each side is classified against its accepted types, then the relation is classified:
 * SAME_TYPE needs a type both operands can have; ELEMENT_OF needs a type the left operand
 * and the right list's elements can share (unknown elements are a runtime check). Unknown
 * operand types (null) are runtime checks, never errors.
 */
final class OperandCompatibility {

	/**
	 * Classifies a rule.
	 *
	 * @param OperatorDefinition $operator Operator contract.
	 * @param StaticType|null    $left     Left operand type, when known.
	 * @param StaticType|null    $right    Right operand type, when present and known.
	 * @return array{left: TypeCompatibility, right: TypeCompatibility, relation: TypeCompatibility}
	 */
	public static function check( OperatorDefinition $operator, ?StaticType $left, ?StaticType $right ): array {
		$result = array(
			'left'     => null === $left ? TypeCompatibility::RUNTIME : $left->compatibility( $operator->left_types() ),
			'right'    => TypeCompatibility::ALWAYS,
			'relation' => TypeCompatibility::ALWAYS,
		);

		if ( ! $operator->requires_right() ) {
			return $result;
		}

		if ( null === $right ) {
			$result['right']    = TypeCompatibility::RUNTIME;
			$result['relation'] = TypeCompatibility::RUNTIME;

			return $result;
		}

		$result['right'] = $right->compatibility( $operator->right_types() );

		if ( null === $left ) {
			$result['relation'] = TypeCompatibility::RUNTIME;

			return $result;
		}

		if ( OperandRelation::SAME_TYPE === $operator->relation() ) {
			$result['relation'] = self::shared( $left->types(), $right->types() );
		} elseif ( OperandRelation::ELEMENT_OF === $operator->relation() ) {
			$elements           = $right->element_types();
			$result['relation'] = null === $elements || array() === $elements ? TypeCompatibility::RUNTIME : self::shared( $left->types(), $elements );
		}

		return $result;
	}

	/**
	 * Classifies whether two type sets can meet: NEVER without a common type, ALWAYS when both
	 * are the same single type, otherwise RUNTIME.
	 *
	 * @param array $first  Types.
	 * @param array $second Types.
	 *
	 * @phpstan-param list<ValueType> $first
	 * @phpstan-param list<ValueType> $second
	 */
	private static function shared( array $first, array $second ): TypeCompatibility {
		$common = array_filter( $first, static fn ( ValueType $type ): bool => in_array( $type, $second, true ) );

		if ( array() === $common ) {
			return TypeCompatibility::NEVER;
		}

		return 1 === count( $first ) && $first === $second ? TypeCompatibility::ALWAYS : TypeCompatibility::RUNTIME;
	}
}
