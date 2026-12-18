<?php
/**
 * Delivery claim.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * A won claim on a delivery: the lease token that fences its final write, and the number of
 * the attempt it started.
 */
final class Claim {

	/**
	 * Constructor.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $token       Lease token (64 hex characters).
	 * @param int    $attempt_no  Attempt number, from 1.
	 */
	public function __construct(
		public readonly int $delivery_id,
		public readonly string $token,
		public readonly int $attempt_no
	) {
	}
}
