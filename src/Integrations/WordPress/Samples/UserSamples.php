<?php
/**
 * Synthetic user samples.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Samples;

use WPVibes\WebhookCraft\Domain\Data\DataValue;

/**
 * Synthetic users for previews (ARCHITECTURE.md §14.2; ADR-0026). They contain no real data
 * and are never read from or written to the database.
 */
final class UserSamples {

	public const BASIC = 'synthetic.user.basic';

	/**
	 * The synthetic user's ID. No user with this ID is read.
	 */
	public const USER_ID = 1042;

	/**
	 * Sample IDs with their labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array( self::BASIC => __( 'Sample new user (synthetic)', 'webhook-craft' ) );
	}

	/**
	 * The user fields of a sample, or null for an unknown ID.
	 *
	 * @param string $sample_id Sample ID.
	 * @return array<string, DataValue>|null
	 */
	public static function fields( string $sample_id ): ?array {
		if ( self::BASIC !== $sample_id ) {
			return null;
		}

		return array(
			'user.id'            => DataValue::integer( self::USER_ID ),
			'user.display_name'  => DataValue::string( 'Asha Verma' ),
			'user.first_name'    => DataValue::string( 'Asha' ),
			'user.last_name'     => DataValue::string( 'Verma' ),
			'user.email'         => DataValue::string( 'asha@example.com' ),
			'user.roles'         => DataValue::list_of( array( DataValue::string( 'subscriber' ) ) ),
			'user.registered_at' => DataValue::datetime( '2026-03-20T09:30:00Z' ),
		);
	}
}
