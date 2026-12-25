<?php
/**
 * The fake provider's availability.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support\Ai;

use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;

/**
 * Always configured, without any request.
 */
final class FakeAiAvailability implements ProviderAvailabilityInterface {

	/**
	 * Whether the provider can be used.
	 */
	public function isConfigured(): bool {
		return true;
	}
}
