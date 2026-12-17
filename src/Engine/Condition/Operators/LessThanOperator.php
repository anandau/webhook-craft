<?php
/**
 * Condition operator lt.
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
 * `lt`: exact ordering of two integers, two decimals or two datetimes (by instant). Mixed types are an error, never coerced.
 */
final class LessThanOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'lt', 'Less than', self::ordered(), OperandRelation::SAME_TYPE, self::ordered() );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		return null !== $right && ValueComparator::order( $left, $right ) < 0;
	}
}
