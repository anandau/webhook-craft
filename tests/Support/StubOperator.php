<?php
/**
 * Stub condition operator for validation tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use LogicException;
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;

/**
 * Operator that declares a definition for validation only. Evaluation is checkpoint 1B.
 */
final class StubOperator implements ConditionOperatorInterface {

	/**
	 * Constructor.
	 *
	 * @param OperatorDefinition $definition Definition.
	 */
	public function __construct( private readonly OperatorDefinition $definition ) {
	}

	/**
	 * Definition.
	 */
	public function definition(): OperatorDefinition {
		return $this->definition;
	}

	/**
	 * Not available before checkpoint 1B.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 * @throws LogicException Always.
	 */
	public function evaluate( DataValue $left, ?DataValue $right ): bool {
		throw new LogicException( 'not_implemented_in_checkpoint_1a' );
	}
}
