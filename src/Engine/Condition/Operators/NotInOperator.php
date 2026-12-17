<?php
/**
 * Condition operator not_in.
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
 * `not_in`: the negation of `in` for present operands. A missing operand is false.
 */
final class NotInOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'not_in', 'Is not one of', self::scalars(), OperandRelation::ELEMENT_OF, array( ValueType::LIST ) );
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
				return false;
			}
		}

		return true;
	}
}
