<?php
/**
 * Attempt outcome.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * How an attempt ended, and the delivery state it leads to.
 */
final class AttemptOutcome {

	// Attempt outcomes, as stored in the attempt table.
	public const SENDING       = 'sending';
	public const DELIVERED     = 'delivered';
	public const HTTP_ERROR    = 'http_error';
	public const NOT_SENT      = 'not_sent';
	public const UNKNOWN       = 'unknown';
	public const BLOCKED       = 'blocked';
	public const CANCELLED     = 'cancelled';
	public const LEASE_EXPIRED = 'lease_expired';

	/**
	 * Constructor.
	 *
	 * @param string      $status          Delivery state after the attempt (a DeliveryRecord state).
	 * @param string      $outcome         Attempt outcome.
	 * @param int|null    $http_status     HTTP status, when a response arrived.
	 * @param string|null $error_code      Stable error code.
	 * @param string|null $next_attempt_at Next attempt (UTC DATETIME), only for retry_wait.
	 * @param int|null    $duration_ms     Time spent sending.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $outcome,
		public readonly ?int $http_status = null,
		public readonly ?string $error_code = null,
		public readonly ?string $next_attempt_at = null,
		public readonly ?int $duration_ms = null
	) {
	}
}
