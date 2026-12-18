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

	public const QUEUED             = 'queued';
	public const PREPARATION_FAILED = 'preparation_failed';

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
		public readonly ?string $terminal_at
	) {
	}
}
