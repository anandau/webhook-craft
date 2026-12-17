<?php
/**
 * Base for built-in condition operators.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition\Operators;

use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperatorDefinition;

/**
 * Shared behaviour of the built-in operators (ARCHITECTURE.md §9): a missing operand makes
 * every operator false, including negated ones and `exists`. Present operands reach test().
 * Operand types are checked by the ConditionEvaluator against the definition first; operators
 * still never coerce, and throw InvalidArgumentException with a stable code when called with
 * operands outside their contract.
 */
abstract class BuiltinOperator implements ConditionOperatorInterface {

	/**
	 * Cached definition.
	 *
	 * @var OperatorDefinition|null
	 */
	private ?OperatorDefinition $definition = null;

	/**
	 * Builds the definition.
	 */
	abstract protected function build_definition(): OperatorDefinition;

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand, or null for unary operators.
	 */
	abstract protected function test( DataValue $left, ?DataValue $right ): bool;

	/**
	 * Definition.
	 */
	final public function definition(): OperatorDefinition {
		$this->definition ??= $this->build_definition();

		return $this->definition;
	}

	/**
	 * Evaluates the operator.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand; null only for unary operators.
	 */
	final public function evaluate( DataValue $left, ?DataValue $right ): bool {
		if ( $left->is_missing() || ( null !== $right && $right->is_missing() ) ) {
			return false;
		}

		return $this->test( $left, $right );
	}

	/**
	 * Types that equality and membership accept: every scalar, including null.
	 *
	 * @return list<ValueType>
	 */
	final protected static function scalars(): array {
		return array( ValueType::STRING, ValueType::INTEGER, ValueType::DECIMAL, ValueType::BOOLEAN, ValueType::DATETIME, ValueType::NULL );
	}

	/**
	 * Types that can be ordered.
	 *
	 * @return list<ValueType>
	 */
	final protected static function ordered(): array {
		return array( ValueType::INTEGER, ValueType::DECIMAL, ValueType::DATETIME );
	}
}
