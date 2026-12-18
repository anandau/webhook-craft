<?php
/**
 * A provider answering from a synthetic sample.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Preview;

use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * Stands in for a real provider during a synthetic preview: the same definition, so the same
 * fields, types and sensitivity, but values come from the sample and nothing is read from the
 * site (ADR-0019). A field the sample does not set is missing. The resolver still checks each
 * value against the field's declared type.
 */
final class FixtureProvider implements DataProviderInterface {

	/**
	 * Constructor.
	 *
	 * @param DataProviderInterface    $provider The provider replaced.
	 * @param array<string, DataValue> $values   Field values by ID.
	 */
	public function __construct( private readonly DataProviderInterface $provider, private readonly array $values ) {
	}

	/**
	 * The replaced provider's definition.
	 */
	public function definition(): ProviderDefinition {
		return $this->provider->definition();
	}

	/**
	 * Supports sample events only.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return $event->is_sample;
	}

	/**
	 * The sample's value, or missing.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		return $context->event->is_sample ? ( $this->values[ $field_id ] ?? DataValue::missing() ) : DataValue::missing();
	}
}
