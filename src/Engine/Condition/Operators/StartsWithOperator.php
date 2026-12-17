<?php
/**
 * Condition operator starts_with.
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

/**
 * `starts_with`: case-sensitive prefix test on strings.
 */
final class StartsWithOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'starts_with', 'Starts with', array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
	}

	/**
	 * Tests present operands.
	 *
	 * @param DataValue      $left  Left operand.
	 * @param DataValue|null $right Right operand.
	 * @throws InvalidArgumentException When an operand is outside the contract.
	 */
	protected function test( DataValue $left, ?DataValue $right ): bool {
		$haystack = $left->raw();
		$needle   = null === $right ? null : $right->raw();
		if ( ! is_string( $haystack ) || ! is_string( $needle ) ) {
			throw new InvalidArgumentException( 'webhook_craft_operand_type_mismatch' );
		}

		return str_starts_with( $haystack, $needle );
	}
}
