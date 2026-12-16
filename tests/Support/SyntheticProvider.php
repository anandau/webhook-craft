<?php
/**
 * Synthetic data provider for tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use RuntimeException;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * Provider serving fixed synthetic values and counting resolve calls. Absent values are
 * returned as the missing sentinel.
 */
final class SyntheticProvider implements DataProviderInterface {

	/**
	 * Resolve calls by field ID.
	 *
	 * @var array<string, int>
	 */
	public array $calls = array();

	/**
	 * Constructor.
	 *
	 * @param ProviderDefinition       $definition Definition.
	 * @param array<string, DataValue> $values     Values by field ID.
	 * @param bool                     $supported  Whether the provider supports events.
	 * @param bool                     $fails      Whether resolve() throws a platform-style error.
	 */
	public function __construct(
		private readonly ProviderDefinition $definition,
		private readonly array $values,
		private readonly bool $supported = true,
		private readonly bool $fails = false
	) {
	}

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		return $this->definition;
	}

	/**
	 * Whether the provider supports the event.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return $this->supported;
	}

	/**
	 * Returns the stored value or the missing sentinel.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 * @throws RuntimeException When configured to fail.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$this->calls[ $field_id ] = ( $this->calls[ $field_id ] ?? 0 ) + 1;

		if ( $this->fails ) {
			throw new RuntimeException( 'Platform error for customer 9876543210' );
		}

		return $this->values[ $field_id ] ?? DataValue::missing();
	}
}
