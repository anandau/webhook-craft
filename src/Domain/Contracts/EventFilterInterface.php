<?php
/**
 * Trigger option filter contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Contracts;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;

/**
 * A trigger whose options narrow which of its events a flow receives, for example the post
 * types of `wp.post.published`. Checked before anything is resolved for the flow.
 */
interface EventFilterInterface {

	/**
	 * Whether a flow with these trigger options receives the event.
	 *
	 * @param EventEnvelope $event   Event.
	 * @param DataValue     $options The flow's validated trigger options.
	 */
	public function accepts( EventEnvelope $event, DataValue $options ): bool;
}
