<?php
/**
 * Sample reference.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Event;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Registry\StableId;

/**
 * Selects preview input: a synthetic fixture ID, or an existing source record that the
 * caller must separately be authorized to read. Samples never reach live dispatch.
 */
final class SampleReference {

	/**
	 * Constructor.
	 *
	 * @param string|null          $fixture_id Namespaced synthetic fixture ID, e.g. `synthetic.order.basic`.
	 * @param EntityReference|null $record     Existing record, when previewing with real data.
	 */
	private function __construct(
		public readonly ?string $fixture_id,
		public readonly ?EntityReference $record
	) {
	}

	/**
	 * Synthetic fixture sample.
	 *
	 * @param string $fixture_id Fixture ID.
	 * @throws InvalidArgumentException When the ID is invalid.
	 */
	public static function fixture( string $fixture_id ): self {
		if ( ! StableId::is_namespaced( $fixture_id ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_fixture_id' );
		}

		return new self( $fixture_id, null );
	}

	/**
	 * Existing source record sample.
	 *
	 * @param EntityReference $record Record.
	 */
	public static function record( EntityReference $record ): self {
		return new self( null, $record );
	}

	/**
	 * Whether this is a synthetic fixture.
	 */
	public function is_synthetic(): bool {
		return null !== $this->fixture_id;
	}
}
