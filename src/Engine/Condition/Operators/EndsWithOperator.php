<?php
/**
 * Condition operator ends_with.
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
 * `ends_with`: case-sensitive suffix test on strings.
 */
final class EndsWithOperator extends BuiltinOperator {

	/**
	 * Definition.
	 */
	protected function build_definition(): OperatorDefinition {
		return new OperatorDefinition( 'ends_with', 'Ends with', array( ValueType::STRING ), OperandRelation::SAME_TYPE, array( ValueType::STRING ) );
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

		return str_ends_with( $haystack, $needle );
	}
}
