<?php
/**
 * Fake operator test double.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;

/**
 * Operator double used only to exercise registry kind checks.
 */
final class FakeOperator implements ConditionOperatorInterface {

	/**
	 * Definition.
	 */
	public function definition(): OperatorDefinition {
		return new OperatorDefinition( 'equals', 'Equals', array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	/**
	 * Always false.
	 *
	 * @param DataValue      $left  Left.
	 * @param DataValue|null $right Right.
	 */
	public function evaluate( DataValue $left, ?DataValue $right ): bool {
		return false;
	}
}
