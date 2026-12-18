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
 * request, its URL, headers or body, the idempotency key, or the source record.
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
		public readonly ?string $terminal_at
	) {
	}
}
