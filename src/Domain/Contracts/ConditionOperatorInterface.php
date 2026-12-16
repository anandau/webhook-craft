<?php
/**
 * Condition operator contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;
use WPVibes\WebhookCraft\Domain\Registry\RegistrableInterface;

/**
 * A type-strict condition operator (ARCHITECTURE.md §9). No PHP loose comparison; a missing
 * operand makes every comparison false, including negated ones.
 */
interface ConditionOperatorInterface extends RegistrableInterface {

	/**
	 * Operator definition.
	 */
	public function definition(): OperatorDefinition;

	/**
	 * Evaluates the operator.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand; null only for unary operators.
	 */
	public function evaluate( DataValue $left, ?DataValue $right ): bool;
}
