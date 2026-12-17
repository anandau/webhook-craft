<?php
/**
 * Condition operator is_false.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition\Operators;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;

/**
 * `is_false`: the boolean `false`. Null, zero and empty strings are not false.
 */
final class IsFalseOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'is_false', 'Is false', array( ValueType::BOOLEAN, ValueType::NULL ), OperandRelation::NONE );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		return false === $left->raw();
	}
}
