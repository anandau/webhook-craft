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
	 * @param Sensitivity $first  First classification.
	 * @param Sensitivity $second Second classification.
	 */
	public static function highest( Sensitivity $first, Sensitivity $second ): self {
		return self::PERSONAL === $first || self::PERSONAL === $second ? self::PERSONAL : self::STANDARD;
	}
}
