<?php
/**
 * Condition evaluation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition;

use Closure;
use Exception;
use Throwable;
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Registry\OperandRelation;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;

/**
 * Evaluates a validated condition group (ARCHITECTURE.md §9).
 *
 * - Groups short-circuit: `all` stops at the first false child, `any` at the first true one.
 *   Skipped children are not evaluated, so they cannot fail.
 * - A rule evaluates its left operand first. A missing left operand makes the rule false
 *   without evaluating the right one; a missing right operand also makes it false. This holds
 *   for every operator, including `not_equals`, `not_in` and `exists`.
 * - Present operands are checked against the operator's contract, with no coercion:
 *   - a type the operator does not accept is `webhook_craft_operand_type_mismatch` at `/left`
 *     or `/right`;
 *   - for `same_type` operators, two non-null operands of different types are
 *     `webhook_craft_operands_incompatible` at the rule (null with a value is a plain result:
 *     `equals` is false);
 *   - for `element_of` operators, list elements of other types are unequal, not errors.
 * - Operator failures become stable codes at the rule; messages are never kept unless they
 *   are `webhook_craft_*` codes.
 * - Each rule consumes one operation, and each group one level of depth, of the shared budget.
 *
 * Operand nodes are evaluated by the caller (the node compiler, checkpoint 1C), so transforms,
 * templates and missing-value policies apply exactly as in the payload.
 */
final class ConditionEvaluator {

	private const ERROR_CODE_PATTERN = '/^webhook_craft_[a-z0-9_]+\z/';

	/**
	 * Constructor.
	 *
	 * @param EngineCatalog $catalog Catalog.
	 */
	public function __construct( private readonly EngineCatalog $catalog ) {
	}

	/**
	 * Evaluates a condition group.
	 *
	 * @param DataValue         $group    Group `{kind: group, mode, children}`.
	 * @param Path              $path     Location of the group.
	 * @param Closure           $operands Evaluates an operand node.
	 * @param EvaluationContext $context  Evaluation context.
	 * @throws EvaluationException When a rule or operand fails, or a limit is exceeded.
	 *
	 * @phpstan-param Closure(DataValue, Path): DataValue $operands
	 */
	public function evaluate( DataValue $group, Path $path, Closure $operands, EvaluationContext $context ): bool {
		if ( ValueType::OBJECT !== $group->type() ) {
			throw new EvaluationException( 'webhook_craft_invalid_type', $path );
		}

		$kind = $group->object_get( 'kind' );
		$kind = $kind->is_missing() ? null : $kind->raw();
		if ( 'rule' === $kind ) {
			return $this->rule( $group, $path, $operands, $context );
		}

		if ( 'group' !== $kind ) {
			throw new EvaluationException( 'webhook_craft_invalid_condition', $path );
		}

		$mode     = $group->object_get( 'mode' );
		$children = $group->object_get( 'children' );
		$mode_raw = $mode->is_missing() ? null : $mode->raw();
		if ( ( 'all' !== $mode_raw && 'any' !== $mode_raw ) || $children->is_missing() || ValueType::LIST !== $children->type() ) {
			throw new EvaluationException( 'webhook_craft_invalid_condition', $path );
		}

		if ( array() === $children->list_items() ) {
			throw new EvaluationException( 'webhook_craft_empty_group', $path );
		}

		$context->budget()->enter( $path );
		try {
			$stop_on = 'any' === $mode_raw;
			foreach ( $children->list_items() as $index => $child ) {
				if ( $stop_on === $this->evaluate( $child, $path->with( 'children' )->with( $index ), $operands, $context ) ) {
					return $stop_on;
				}
			}

			return ! $stop_on;
		} finally {
			$context->budget()->leave();
		}
	}

	/**
	 * Evaluates one rule.
	 *
	 * @param DataValue         $rule     Rule `{kind: rule, left, operator, right?}`.
	 * @param Path              $path     Rule location.
	 * @param Closure           $operands Operand evaluator.
	 * @param EvaluationContext $context  Evaluation context.
	 * @throws EvaluationException When the rule fails.
	 *
	 * @phpstan-param Closure(DataValue, Path): DataValue $operands
	 */
	private function rule( DataValue $rule, Path $path, Closure $operands, EvaluationContext $context ): bool {
		$context->budget()->consume( $path );

		$operator_id = $rule->object_get( 'operator' );
		$operator_id = $operator_id->is_missing() ? null : $operator_id->raw();
		$operator    = is_string( $operator_id ) ? $this->catalog->operator( $operator_id ) : null;
		if ( null === $operator ) {
			throw new EvaluationException( 'webhook_craft_unknown_operator', $path->with( 'operator' ) );
		}

		$definition = $operator->definition();
		$left_node  = $rule->object_get( 'left' );
		$right_node = $rule->object_get( 'right' );
		if ( $left_node->is_missing() || $definition->requires_right() === $right_node->is_missing() ) {
			throw new EvaluationException( 'webhook_craft_invalid_condition', $path );
		}

		$left = $operands( $left_node, $path->with( 'left' ) );
		if ( $left->is_missing() ) {
			return false;
		}

		$right = null;
		if ( $definition->requires_right() ) {
			$right = $operands( $right_node, $path->with( 'right' ) );
			if ( $right->is_missing() ) {
				return false;
			}
		}

		self::check_operands( $operator, $left, $right, $path );

		try {
			return $operator->evaluate( $left, $right );
		} catch ( Exception $e ) {
			$code = 1 === preg_match( self::ERROR_CODE_PATTERN, $e->getMessage() ) ? $e->getMessage() : 'webhook_craft_operator_failed';
			throw new EvaluationException( $code, $path );
		} catch ( Throwable ) {
			throw new EvaluationException( 'webhook_craft_operator_failed', $path );
		}
	}

	/**
	 * Checks present operands against the operator's contract.
	 *
	 * @param ConditionOperatorInterface $operator Operator.
	 * @param DataValue                  $left     Left operand.
	 * @param DataValue|null             $right    Right operand.
	 * @param Path                       $path     Rule location.
	 * @throws EvaluationException When an operand is outside the contract.
	 */
	private static function check_operands( ConditionOperatorInterface $operator, DataValue $left, ?DataValue $right, Path $path ): void {
		$definition = $operator->definition();

		if ( ! in_array( $left->type(), $definition->left_types(), true ) ) {
			throw new EvaluationException( 'webhook_craft_operand_type_mismatch', $path->with( 'left' ) );
		}

		if ( null === $right ) {
			return;
		}

		if ( ! in_array( $right->type(), $definition->right_types(), true ) ) {
			throw new EvaluationException( 'webhook_craft_operand_type_mismatch', $path->with( 'right' ) );
		}

		if ( OperandRelation::SAME_TYPE === $definition->relation()
			&& $left->type() !== $right->type()
			&& ValueType::NULL !== $left->type()
			&& ValueType::NULL !== $right->type() ) {
			throw new EvaluationException( 'webhook_craft_operands_incompatible', $path );
		}
	}
}
