<?php
/**
 * Condition operator is_empty.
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
 * `is_empty`: an empty string, list or object. Zero, false and null are not empty.
 */
final class IsEmptyOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'is_empty', 'Is empty', ValueType::data_types(), OperandRelation::NONE );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		$type = $left->type();
		if ( ValueType::STRING === $type ) {
			return '' === $left->raw();
		}

		if ( ValueType::LIST === $type || ValueType::OBJECT === $type ) {
			return array() === $left->raw();
		}

		return false;
	}
}
