<?php
/**
 * Condition operator in.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition\Operators;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Engine\Data\ValueComparator;

/**
 * `in`: whether the left value equals an element of the right list (type-strict, as `equals`). Elements of other types are simply unequal.
 */
final class InOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'in', 'Is one of', self::scalars(), OperandRelation::ELEMENT_OF, array( ValueType::LIST ) );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 * @throws InvalidArgumentException When an operand is outside the contract.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		if ( null === $right || ValueType::LIST !== $right->type() ) {
			throw new InvalidArgumentException( 'webhook_craft_operand_type_mismatch' );
		}

		foreach ( $right->list_items() as $element ) {
			if ( ValueComparator::equal( $left, $element ) ) {
				return true;
			}
		}

		return false;
	}
}
