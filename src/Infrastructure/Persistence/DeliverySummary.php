<?php
/**
 * Delivery summary.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * A delivery as history shows it: identifiers, state and outcome only. It never holds the
 * request, its URL, headers or body, the idempotency key, or any value of the source record:
 * only that record's type and ID.
 */
final class DeliverySummary {

	/**
	 * Constructor.
	 *
	 * @param int         $id               ID.
	 * @param string      $uuid             UUID.
	 * @param int         $flow_id          Flow ID.
	 * @param string      $trigger_id       Trigger ID.
	 * @param string      $status           State.
	 * @param bool        $is_test          Whether it was a test send.
	 * @param int         $attempt_count    Attempts so far.
	 * @param int         $max_attempts     Attempt limit.
	 * @param int|null    $last_http_status Last HTTP status.
	 * @param string|null $last_error_code  Last error code.
	 * @param string      $created_at       Created (UTC DATETIME).
	 * @param string|null $next_attempt_at  Next attempt (UTC DATETIME).
	 * @param string|null $terminal_at      Terminal (UTC DATETIME).
	 * @param string|null $source_type      Source record type.
	 * @param int|null    $source_id        Source record ID.
	 * @param int|null    $parent_id        The delivery it replays.
	 * @param string|null $replay_mode      `preserve` or `new`, for a replay.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly int $flow_id,
		public readonly string $trigger_id,
		public readonly string $status,
		public readonly bool $is_test,
		public readonly int $attempt_count,
		public readonly int $max_attempts,
		public readonly ?int $last_http_status,
		public readonly ?string $last_error_code,
		public readonly string $created_at,
		public readonly ?string $next_attempt_at,
		public readonly ?string $terminal_at,
		public readonly ?string $source_type = null,
		public readonly ?int $source_id = null,
		public readonly ?int $parent_id = null,
		public readonly ?string $replay_mode = null
	) {
	}
}
