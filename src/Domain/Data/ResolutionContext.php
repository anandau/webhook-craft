<?php
/**
 * Resolution context.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * Event-wide context handed to providers (ARCHITECTURE.md §6.3).
 *
 * It carries the event only. The memo of resolved values is private to the resolver and
 * keyed by this object, so providers cannot read or write other fields' cached values
 * (ADR-0012). One instance per event is shared by every matched flow.
 */
final class ResolutionContext {

	/**
	 * Constructor.
	 *
	 * @param EventEnvelope $event Event being processed.
	 */
	public function __construct( public readonly EventEnvelope $event ) {
	}
}
