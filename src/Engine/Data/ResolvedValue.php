<?php
/**
 * Resolved value.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;

/**
 * A resolved reference: the typed value (possibly the missing sentinel) and the
 * sensitivity of the field it came from.
 */
final class ResolvedValue {

	/**
	 * Constructor.
	 *
	 * @param DataValue   $value       Value.
	 * @param Sensitivity $sensitivity Sensitivity of the source field.
	 */
	public function __construct(
		public readonly DataValue $value,
		public readonly Sensitivity $sensitivity
	) {
	}
}
