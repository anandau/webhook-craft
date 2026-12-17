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
 * depth, collection size and the bytes of text the evaluation creates (templates and
 * transform results, ADR-0014). Nested iteration shares the same budget. Exceeding a limit
 * is a typed error, never a partial result.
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
	 * Bytes of created text charged so far.
	 *
	 * @var int
	 */
	private int $data_bytes = 0;

	/**
	 * Constructor.
	 *
	 * @param int $max_operations          Maximum operations per evaluation.
	 * @param int $max_depth               Maximum recursion depth.
	 * @param int $max_collection_elements Maximum elements per iterated collection.
	 * @param int $max_data_bytes          Maximum bytes of text created per evaluation.
	 * @throws InvalidArgumentException When a limit is not positive.
	 */
	public function __construct(
		private readonly int $max_operations = FlowSchema::MAX_EVALUATION_OPS,
		private readonly int $max_depth = FlowSchema::MAX_EVALUATION_DEPTH,
		private readonly int $max_collection_elements = FlowSchema::MAX_LIST_ELEMENTS,
		private readonly int $max_data_bytes = FlowSchema::MAX_EVALUATION_DATA_BYTES
	) {
		if ( $max_operations < 1 || $max_depth < 1 || $max_collection_elements < 1 || $max_data_bytes < 1 ) {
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
			EvaluationException::raise( 'webhook_craft_operation_budget_exceeded', $path );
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
			EvaluationException::raise( 'webhook_craft_recursion_limit_exceeded', $path );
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
			EvaluationException::raise( 'webhook_craft_collection_too_large', $path );
		}
	}

	/**
	 * Charges bytes of newly created text. Called before the text is kept, so an evaluation
	 * stops before it retains more than the limit, wherever the text ends up.
	 *
	 * @param int  $bytes Bytes created.
	 * @param Path $path  Location, for errors.
	 * @throws EvaluationException When the data budget is exhausted.
	 */
	public function charge_bytes( int $bytes, Path $path ): void {
		$this->data_bytes += max( 0, $bytes );

		if ( $this->data_bytes > $this->max_data_bytes ) {
			EvaluationException::raise( 'webhook_craft_data_budget_exceeded', $path );
		}
	}

	/**
	 * Bytes of created text charged so far.
	 */
	public function data_bytes_used(): int {
		return $this->data_bytes;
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
