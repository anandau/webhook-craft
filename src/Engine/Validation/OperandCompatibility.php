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
 * Each side is classified against its accepted types, then the relation is classified using
 * only the types each side may have that its side also accepts: SAME_TYPE needs such a type
 * both operands can have; ELEMENT_OF needs such a left type the right list's elements can
 * share (unknown elements are a runtime check). Unknown operand types (null) are runtime
 * checks, never errors.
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

		// The relation only considers the types each side may have *and* the operator accepts:
		// a type that is rejected on its own side can never satisfy the relation.
		$left_types = self::allowed( $left->types(), $operator->left_types() );

		// When a side has no accepted type at all, that side is already NEVER and reported, so
		// the relation adds no second error.
		if ( OperandRelation::SAME_TYPE === $operator->relation() ) {
			$right_types = self::allowed( $right->types(), $operator->right_types() );
			if ( array() !== $left_types && array() !== $right_types ) {
				$result['relation'] = self::shared( $left_types, $right_types );
			} else {
				$result['relation'] = TypeCompatibility::RUNTIME;
			}
		} elseif ( OperandRelation::ELEMENT_OF === $operator->relation() ) {
			$elements = $right->element_types();
			if ( null !== $elements && array() !== $elements && array() !== $left_types ) {
				$result['relation'] = self::shared( $left_types, $elements );
			} else {
				$result['relation'] = TypeCompatibility::RUNTIME;
			}
		}

		return $result;
	}

	/**
	 * The possible types that are also accepted, keeping order.
	 *
	 * @param array $possible Possible types.
	 * @param array $accepted Accepted types.
	 * @return list<ValueType>
	 *
	 * @phpstan-param list<ValueType> $possible
	 * @phpstan-param list<ValueType> $accepted
	 */
	private static function allowed( array $possible, array $accepted ): array {
		return array_values( array_filter( $possible, static fn ( ValueType $type ): bool => in_array( $type, $accepted, true ) ) );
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
