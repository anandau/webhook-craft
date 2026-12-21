<?php
/**
 * Data subject resolution.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Privacy;

use WPVibes\WebhookCraft\Domain\Event\EntityReference;

/**
 * Finds whose personal data an event's source record holds (decision D68).
 */
interface SubjectResolverInterface {

	/**
	 * The identity of the record's data subject (DataSubject), or null when it has none.
	 *
	 * @param EntityReference $entity Source record.
	 * @throws \RuntimeException When the record cannot be read.
	 */
	public function subject( EntityReference $entity ): ?string;
}
