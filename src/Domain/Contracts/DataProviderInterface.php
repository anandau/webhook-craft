<?php
/**
 * Data provider contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Domain\Registry\RegistrableInterface;

/**
 * Supplies typed values for the root fields it declares (ARCHITECTURE.md §5, §6.2, §6.3).
 *
 * Providers are resolved through the registry by field ID, never by object introspection.
 * They return the missing sentinel for an absent value, explicit null only for nullable
 * fields, and values of exactly the declared type; the resolver rejects anything else.
 * Providers must not perform outbound HTTP and must not mutate the event.
 */
interface DataProviderInterface extends RegistrableInterface {

	/**
	 * Provider definition, including its typed field catalog.
	 */
	public function definition(): ProviderDefinition;

	/**
	 * Whether this provider can supply data for the event (contextual availability).
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool;

	/**
	 * Resolves one declared root field.
	 *
	 * @param string            $field_id Declared field ID, e.g. `order.billing.phone`.
	 * @param ResolutionContext $context  Event-wide resolution context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue;
}
