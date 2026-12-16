<?php
/**
 * Operand relation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * How a condition operator's right operand relates to its left operand (ARCHITECTURE.md §9,
 * ADR-0012).
 */
enum OperandRelation: string {

	/**
	 * Unary operator: no right operand (`exists`, `is_null`, `is_empty`, `is_true`, `is_false`).
	 */
	case NONE = 'none';

	/**
	 * Both operands must be able to have the same type (`equals`, `gt`, `starts_with`, …).
	 */
	case SAME_TYPE = 'same_type';

	/**
	 * The right operand is a list and the left operand must be able to have the type of its
	 * elements (`in`, `not_in`).
	 */
	case ELEMENT_OF = 'element_of';

	/**
	 * Each operand is checked only against its own accepted types.
	 */
	case INDEPENDENT = 'independent';
}
