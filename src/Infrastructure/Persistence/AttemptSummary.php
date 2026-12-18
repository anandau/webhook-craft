<?php
/**
 * Attempt summary.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * One attempt as history shows it. Response excerpts are off by default and not read here.
 */
final class AttemptSummary {

	/**
	 * Constructor.
	 *
	 * @param int         $attempt_no  Attempt number.
	 * @param string      $started_at  Started (UTC DATETIME).
	 * @param string|null $finished_at Finished (UTC DATETIME).
	 * @param string      $outcome     Outcome.
	 * @param int|null    $http_status HTTP status.
	 * @param int|null    $duration_ms Duration.
	 * @param string|null $error_code  Error code.
	 */
	public function __construct(
		public readonly int $attempt_no,
		public readonly string $started_at,
		public readonly ?string $finished_at,
		public readonly string $outcome,
		public readonly ?int $http_status,
		public readonly ?int $duration_ms,
		public readonly ?string $error_code
	) {
	}
}
