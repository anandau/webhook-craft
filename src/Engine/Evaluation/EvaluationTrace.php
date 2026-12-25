<?php
/**
 * Evaluation trace.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * Bounded record of evaluation steps, for previews and diagnostics.
 *
 * Entries hold a JSON Pointer, a step name and safe scalar attributes (codes, types,
 * counts, outcomes). Values appear only as the redacted previews of TraceValue: a short
 * preview of a node's final value when it is a standard-sensitivity scalar, never personal
 * data and never intermediate transform results (ADR-0014, decision D8).
 *
 * A trace of made-up sample data may show values: then every scalar, personal or not, and
 * every step's result is previewed, so the formatting drawer can show each step on the
 * sample (ADR-0014 §5 amendment, product owner 2026-12-25). Data from a real record never.
 * After MAX_TRACE_ENTRIES further entries are dropped and the trace is marked truncated.
 */
final class EvaluationTrace {

	/**
	 * Recorded entries.
	 *
	 * @var list<array{pointer: string, step: string, attributes: array<string, string|int|bool>}>
	 */
	private array $entries = array();

	/**
	 * Whether entries were dropped.
	 *
	 * @var bool
	 */
	private bool $truncated = false;

	/**
	 * Constructor.
	 *
	 * @param int  $max_entries  Maximum entries kept.
	 * @param bool $shows_values Whether values are previewed whatever their sensitivity, with
	 *                           each step's result: for made-up sample data only.
	 */
	public function __construct(
		private readonly int $max_entries = FlowSchema::MAX_TRACE_ENTRIES,
		private readonly bool $shows_values = false
	) {
	}

	/**
	 * Whether values may be previewed whatever their sensitivity, and each step's result with
	 * them: only for made-up sample data.
	 */
	public function shows_values(): bool {
		return $this->shows_values;
	}

	/**
	 * Records one step.
	 *
	 * @param Path                           $path       Location.
	 * @param string                         $step       Step name, e.g. `field.resolved`.
	 * @param array<string, string|int|bool> $attributes Safe attributes; values only as TraceValue previews.
	 */
	public function record( Path $path, string $step, array $attributes = array() ): void {
		if ( count( $this->entries ) >= $this->max_entries ) {
			$this->truncated = true;

			return;
		}

		$this->entries[] = array(
			'pointer'    => $path->to_pointer(),
			'step'       => $step,
			'attributes' => $attributes,
		);
	}

	/**
	 * Recorded entries.
	 *
	 * @return list<array{pointer: string, step: string, attributes: array<string, string|int|bool>}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Whether entries were dropped.
	 */
	public function is_truncated(): bool {
		return $this->truncated;
	}
}
