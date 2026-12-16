<?php
/**
 * Registry exception.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

use DomainException;

/**
 * Raised for invalid, duplicate, unknown or late registrations. The message is a stable,
 * value-free error code suitable for safe logging.
 */
final class RegistryException extends DomainException {

	/**
	 * Creates an exception for a stable error code.
	 *
	 * @param string $code Stable error code.
	 */
	public static function because( string $code ): self {
		return new self( $code );
	}
}
