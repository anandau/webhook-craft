<?php
/**
 * Condition operator equals.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition\Operators;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Engine\Data\ValueComparator;

/**
 * `equals`: type-strict equality; decimals by exact value, datetimes by instant. `null` equals only `null`.
 */
final class EqualsOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'equals', 'Equals', self::scalars(), OperandRelation::SAME_TYPE, self::scalars() );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		return null !== $right && ValueComparator::equal( $left, $right );
	}
}
