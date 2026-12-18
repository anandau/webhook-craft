<?php
/**
 * Services the REST routes use.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use WPVibes\WebhookCraft\Application\Flow\CredentialReferences;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Preview\PreviewFlow;
use WPVibes\WebhookCraft\Application\Settings\SendControl;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;

/**
 * The services behind the REST routes, built once per request that needs them.
 */
final class RestServices {

	/**
	 * Constructor.
	 *
	 * @param FlowRepository       $flows       Flows.
	 * @param FlowLifecycle        $lifecycle   Draft, publish, enable and disable.
	 * @param EngineCatalog        $catalog     Current catalog.
	 * @param PreviewFlow          $preview     Preview.
	 * @param array                $samples     Synthetic sample labels by trigger ID, then sample ID.
	 * @param CredentialRepository $credentials Credentials.
	 * @param CredentialReferences $references  Enabled flows per credential.
	 * @param DeliveryQueue        $queue       Delivery queue.
	 * @param SendControl          $control     Pause, resume and origin controls.
	 * @param VaultRotation        $rotation    Records awaiting re-encryption.
	 * @phpstan-param array<string, array<string, string>> $samples
	 */
	public function __construct(
		public readonly FlowRepository $flows,
		public readonly FlowLifecycle $lifecycle,
		public readonly EngineCatalog $catalog,
		public readonly PreviewFlow $preview,
		public readonly array $samples,
		public readonly CredentialRepository $credentials,
		public readonly CredentialReferences $references,
		public readonly DeliveryQueue $queue,
		public readonly SendControl $control,
		public readonly VaultRotation $rotation
	) {
	}
}
