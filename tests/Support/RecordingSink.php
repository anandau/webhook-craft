<?php
/**
 * Recording event sink.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * Keeps every event it receives.
 */
final class RecordingSink implements EventSinkInterface {

	/**
	 * Events received.
	 *
	 * @var list<EventEnvelope>
	 */
	public array $events = array();

	/**
	 * Records an event.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function emit( EventEnvelope $event ): void {
		$this->events[] = $event;
	}
}
