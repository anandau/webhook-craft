<?php
/**
 * Evaluation budget.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * Shared resource budget for one evaluation (ARCHITECTURE.md §7.2): operations, recursion
 * depth and collection size. Nested iteration shares the same budget. Exceeding a limit is
 * a typed error, never a partial result.
 */
final class EvaluationBudget {

	/**
	 * Operations consumed.
	 *
	 * @var int
	 */
	private int $operations = 0;

	/**
	 * Current recursion depth.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Constructor.
	 *
	 * @param int $max_operations          Maximum operations per evaluation.
	 * @param int $max_depth               Maximum recursion depth.
	 * @param int $max_collection_elements Maximum elements per iterated collection.
	 * @throws InvalidArgumentException When a limit is not positive.
	 */
	public function __construct(
		private readonly int $max_operations = FlowSchema::MAX_EVALUATION_OPS,
		private readonly int $max_depth = FlowSchema::MAX_EVALUATION_DEPTH,
		private readonly int $max_collection_elements = FlowSchema::MAX_LIST_ELEMENTS
	) {
		if ( $max_operations < 1 || $max_depth < 1 || $max_collection_elements < 1 ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_budget' );
		}
	}

	/**
	 * Consumes operations.
	 *
	 * @param Path $path       Location, for errors.
	 * @param int  $operations Operations to consume.
	 * @throws EvaluationException When the budget is exhausted.
	 */
	public function consume( Path $path, int $operations = 1 ): void {
		$this->operations += max( 0, $operations );

		if ( $this->operations > $this->max_operations ) {
			throw new EvaluationException( 'webhook_craft_operation_budget_exceeded', $path );
		}
	}

	/**
	 * Enters one recursion level.
	 *
	 * @param Path $path Location, for errors.
	 * @throws EvaluationException When the depth limit is exceeded.
	 */
	public function enter( Path $path ): void {
		++$this->depth;

		if ( $this->depth > $this->max_depth ) {
			--$this->depth;
			throw new EvaluationException( 'webhook_craft_recursion_limit_exceeded', $path );
		}
	}

	/**
	 * Leaves one recursion level.
	 */
	public function leave(): void {
		$this->depth = max( 0, $this->depth - 1 );
	}

	/**
	 * Asserts that a collection can be iterated.
	 *
	 * @param int  $size Number of elements.
	 * @param Path $path Location, for errors.
	 * @throws EvaluationException When the collection is too large.
	 */
	public function assert_collection_size( int $size, Path $path ): void {
		if ( $size > $this->max_collection_elements ) {
			throw new EvaluationException( 'webhook_craft_collection_too_large', $path );
		}
	}

	/**
	 * Operations consumed so far.
	 */
	public function operations_used(): int {
		return $this->operations;
	}

	/**
	 * Current recursion depth.
	 */
	public function depth(): int {
		return $this->depth;
	}
}
