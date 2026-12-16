<?php
/**
 * Trigger contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\RegistrableInterface;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;

/**
 * A trigger adapter (ARCHITECTURE.md §5, §6.1). Adapters live in Integrations/ and are the
 * only place platform hooks are touched; the contract itself is platform-free.
 */
interface TriggerInterface extends RegistrableInterface {

	/**
	 * Trigger definition.
	 */
	public function definition(): TriggerDefinition;

	/**
	 * Subscribes to the platform event and forwards normalized events to the sink.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void;

	/**
	 * Builds a sample event for preview. The result must have `isSample = true`.
	 *
	 * @param SampleReference $reference Sample reference.
	 */
	public function sample( SampleReference $reference ): EventEnvelope;
}
