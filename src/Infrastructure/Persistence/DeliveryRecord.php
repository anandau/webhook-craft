<?php
/**
 * Delivery record.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * A delivery row, without its encrypted request.
 */
final class DeliveryRecord {

	// States of ARCHITECTURE.md §11.1. Every state but queued, retry_wait and sending is terminal.
	public const QUEUED             = 'queued';
	public const RETRY_WAIT         = 'retry_wait';
	public const SENDING            = 'sending';
	public const DELIVERED          = 'delivered';
	public const FAILED             = 'failed';
	public const UNKNOWN            = 'unknown';
	public const BLOCKED            = 'blocked';
	public const CANCELLED          = 'cancelled';
	public const PREPARATION_FAILED = 'preparation_failed';

	public const TERMINAL = array( self::DELIVERED, self::FAILED, self::UNKNOWN, self::BLOCKED, self::CANCELLED, self::PREPARATION_FAILED );

	/**
	 * Constructor.
	 *
	 * @param int         $id              ID.
	 * @param string      $uuid            UUID.
	 * @param int         $flow_id         Flow ID.
	 * @param int         $revision_id     Revision ID.
	 * @param string      $event_uuid      Event ID.
	 * @param string      $trigger_id      Trigger ID.
	 * @param string|null $source_type     Source record type.
	 * @param int|null    $source_id       Source record ID.
	 * @param string      $dedupe_hash     Deduplication hash.
	 * @param string      $status          Status.
	 * @param bool        $has_request     Whether a frozen request is stored.
	 * @param int|null    $credential_id   Credential ID.
	 * @param string      $idempotency_key Stable idempotency key.
	 * @param string      $retry_mode      Retry mode.
	 * @param int         $attempt_count   Attempts so far.
	 * @param int         $max_attempts    Attempt limit.
	 * @param string|null $next_attempt_at Next attempt (UTC DATETIME).
	 * @param string|null $last_error_code Last error code.
	 * @param string      $created_at      Created (UTC DATETIME).
	 * @param string|null $terminal_at     Terminal (UTC DATETIME).
	 * @param bool        $is_test         Whether it is a test send (D37).
	 * @param int|null    $parent_id       The delivery it replays.
	 * @param string|null $replay_mode     `preserve` or `new` idempotency key, for a replay.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly int $flow_id,
		public readonly int $revision_id,
		public readonly string $event_uuid,
		public readonly string $trigger_id,
		public readonly ?string $source_type,
		public readonly ?int $source_id,
		public readonly string $dedupe_hash,
		public readonly string $status,
		public readonly bool $has_request,
		public readonly ?int $credential_id,
		public readonly string $idempotency_key,
		public readonly string $retry_mode,
		public readonly int $attempt_count,
		public readonly int $max_attempts,
		public readonly ?string $next_attempt_at,
		public readonly ?string $last_error_code,
		public readonly string $created_at,
		public readonly ?string $terminal_at,
		public readonly bool $is_test = false,
		public readonly ?int $parent_id = null,
		public readonly ?string $replay_mode = null
	) {
	}
}
