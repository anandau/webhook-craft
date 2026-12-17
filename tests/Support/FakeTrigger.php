<?php
/**
 * Fake trigger for tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use LogicException;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;

/**
 * Trigger that only carries a definition; it never subscribes to platform events.
 */
final class FakeTrigger implements TriggerInterface {

	/**
	 * Constructor.
	 *
	 * @param TriggerDefinition $definition Definition.
	 */
	public function __construct( private readonly TriggerDefinition $definition ) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TriggerDefinition {
		return $this->definition;
	}

	/**
	 * Not used in pure tests.
	 *
	 * @param EventSinkInterface $sink Sink.
	 * @throws LogicException Always.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		throw new LogicException( 'not_used_in_pure_tests' );
	}

	/**
	 * Not used in pure tests.
	 *
	 * @param SampleReference $reference Reference.
	 * @throws LogicException Always.
	 */
	public function sample( SampleReference $reference ): EventEnvelope {
		throw new LogicException( 'not_used_in_pure_tests' );
	}
}
