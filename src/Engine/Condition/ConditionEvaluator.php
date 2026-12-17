<?php
/**
 * Condition evaluation.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition;

use Closure;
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
 * Operand nodes are evaluated by the caller (the node compiler), so transforms and templates
 * apply exactly as in the payload. A missing-value policy applies to an operand only when the
 * operand sets `on_missing` itself; the flow-wide policy does not (decision D7, ADR-0014).
 *
 * With a trace, each rule records its operator and outcome (and which operand was missing),
 * each group its mode and outcome, and each short-circuited child `condition.skipped`.
 * Operand values are described by the node compiler, redacted by default.
 */
final class ConditionEvaluator {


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
			EvaluationException::raise( 'webhook_craft_invalid_type', $path );
		}

		$kind = $group->object_get( 'kind' );
		$kind = $kind->is_missing() ? null : $kind->raw();
		if ( 'rule' === $kind ) {
			return $this->rule( $group, $path, $operands, $context );
		}

		if ( 'group' !== $kind ) {
			EvaluationException::raise( 'webhook_craft_invalid_condition', $path );
		}

		$mode     = $group->object_get( 'mode' );
		$children = $group->object_get( 'children' );
		$mode_raw = $mode->is_missing() ? null : $mode->raw();
		if ( ( 'all' !== $mode_raw && 'any' !== $mode_raw ) || $children->is_missing() || ValueType::LIST !== $children->type() ) {
			EvaluationException::raise( 'webhook_craft_invalid_condition', $path );
		}

		if ( array() === $children->list_items() ) {
			EvaluationException::raise( 'webhook_craft_empty_group', $path );
		}

		$context->budget()->enter( $path );
		try {
			$stop_on = 'any' === $mode_raw;
			$result  = ! $stop_on;
			$items   = $children->list_items();
			foreach ( $items as $index => $child ) {
				if ( $stop_on === $this->evaluate( $child, $path->with( 'children' )->with( $index ), $operands, $context ) ) {
					$result = $stop_on;
					self::trace_skipped( $items, $index + 1, $path, $context );
					break;
				}
			}

			$context->trace()?->record(
				$path,
				'condition.group',
				array(
					'mode'   => $mode_raw,
					'result' => $result,
				)
			);

			return $result;
		} finally {
			$context->budget()->leave();
		}
	}

	/**
	 * Records the children a group did not evaluate because it short-circuited.
	 *
	 * @param array             $children Children.
	 * @param int               $from     First skipped index.
	 * @param Path              $path     Group location.
	 * @param EvaluationContext $context  Evaluation context.
	 *
	 * @phpstan-param list<DataValue> $children
	 */
	private static function trace_skipped( array $children, int $from, Path $path, EvaluationContext $context ): void {
		$trace = $context->trace();
		if ( null === $trace ) {
			return;
		}

		for ( $index = $from, $count = count( $children ); $index < $count; ++$index ) {
			$trace->record( $path->with( 'children' )->with( $index ), 'condition.skipped' );
		}
	}

	/**
	 * Records a rule outcome.
	 *
	 * @param Path              $path     Rule location.
	 * @param string            $operator Operator ID.
	 * @param bool              $result   Outcome.
	 * @param string|null       $missing  `left` or `right` when that operand was missing.
	 * @param EvaluationContext $context  Evaluation context.
	 */
	private static function trace_rule( Path $path, string $operator, bool $result, ?string $missing, EvaluationContext $context ): void {
		$attributes = array(
			'operator' => $operator,
			'result'   => $result,
		);
		if ( null !== $missing ) {
			$attributes['missing'] = $missing;
		}

		$context->trace()?->record( $path, 'condition.rule', $attributes );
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
			EvaluationException::raise( 'webhook_craft_unknown_operator', $path->with( 'operator' ) );
		}

		$definition = $operator->definition();
		$left_node  = $rule->object_get( 'left' );
		$right_node = $rule->object_get( 'right' );
		if ( $left_node->is_missing() || $definition->requires_right() === $right_node->is_missing() ) {
			EvaluationException::raise( 'webhook_craft_invalid_condition', $path );
		}

		$left = $operands( $left_node, $path->with( 'left' ) );
		if ( $left->is_missing() ) {
			self::trace_rule( $path, $definition->id(), false, 'left', $context );

			return false;
		}

		$right = null;
		if ( $definition->requires_right() ) {
			$right = $operands( $right_node, $path->with( 'right' ) );
			if ( $right->is_missing() ) {
				self::trace_rule( $path, $definition->id(), false, 'right', $context );

				return false;
			}
		}

		self::check_operands( $operator, $left, $right, $path );

		try {
			$result = $operator->evaluate( $left, $right );
		} catch ( Throwable $e ) {
			EvaluationException::raise_from( $e, 'webhook_craft_operator_failed', $path );
		}

		self::trace_rule( $path, $definition->id(), $result, null, $context );

		return $result;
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
			EvaluationException::raise( 'webhook_craft_operand_type_mismatch', $path->with( 'left' ) );
		}

		if ( null === $right ) {
			return;
		}

		if ( ! in_array( $right->type(), $definition->right_types(), true ) ) {
			EvaluationException::raise( 'webhook_craft_operand_type_mismatch', $path->with( 'right' ) );
		}

		if ( OperandRelation::SAME_TYPE === $definition->relation()
			&& $left->type() !== $right->type()
			&& ValueType::NULL !== $left->type()
			&& ValueType::NULL !== $right->type() ) {
			EvaluationException::raise( 'webhook_craft_operands_incompatible', $path );
		}
	}
}
