<?php
/**
 * Field sensitivity classification.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

/**
 * Sensitivity of a catalog field. Personal fields (email, phone, address) are redacted by
 * default in previews, traces and agent-facing output. Secrets are never catalog fields.
 */
enum Sensitivity: string {
	case STANDARD = 'standard';
	case PERSONAL = 'personal';

	/**
	 * The more sensitive of two classifications.
	 *
	 * @param Sensitivity $other Other classification.
	 */
	public function max( Sensitivity $other ): self {
		return self::PERSONAL === $this || self::PERSONAL === $other ? self::PERSONAL : self::STANDARD;
	}
}
