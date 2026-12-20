<?php
/**
 * User data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Providers;

use WP_User;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * `user.*` (ARCHITECTURE.md §6.2; ADR-0026), read from the user the event names.
 *
 * Only these fields exist: no password, password hash, activation key, session token,
 * capability list or other user metadata is ever read. A first or last name that is empty
 * or not yet written is missing, so it follows the flow's missing-value policy. Roles are
 * the role slugs, in WordPress's order. Everything but the roles and the registration time
 * is personal data.
 */
final class UserProvider implements DataProviderInterface {

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$personal = Sensitivity::PERSONAL;
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'user',
			__( 'User', 'webhook-craft' ),
			array(
				new FieldDefinition( 'user.id', __( 'User ID', 'webhook-craft' ), ValueType::INTEGER, false, $personal ),
				new FieldDefinition( 'user.display_name', __( 'Display name', 'webhook-craft' ), ValueType::STRING, false, $personal ),
				new FieldDefinition( 'user.first_name', __( 'First name', 'webhook-craft' ), ValueType::STRING, false, $personal, 'Missing when empty or not yet saved.' ),
				new FieldDefinition( 'user.last_name', __( 'Last name', 'webhook-craft' ), ValueType::STRING, false, $personal, 'Missing when empty or not yet saved.' ),
				new FieldDefinition( 'user.email', __( 'Email', 'webhook-craft' ), ValueType::STRING, false, $personal ),
				new FieldDefinition( 'user.roles', __( 'Roles', 'webhook-craft' ), ValueType::LIST, false, $standard, 'Role slugs, such as subscriber or customer.', null, ValueType::STRING ),
				new FieldDefinition( 'user.registered_at', __( 'Registered at', 'webhook-craft' ), ValueType::DATETIME, false, $standard ),
			)
		);
	}

	/**
	 * Whether the event names a user.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return null !== self::user_id( $event );
	}

	/**
	 * Resolves a field; missing when the user no longer exists.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$id   = self::user_id( $context->event );
		$user = null === $id ? false : get_userdata( $id );
		if ( ! $user instanceof WP_User ) {
			return DataValue::missing();
		}

		switch ( $field_id ) {
			case 'user.id':
				return DataValue::integer( $user->ID );
			case 'user.display_name':
				return DataValue::string( (string) $user->display_name );
			case 'user.first_name':
				return self::text( get_user_meta( $user->ID, 'first_name', true ) );
			case 'user.last_name':
				return self::text( get_user_meta( $user->ID, 'last_name', true ) );
			case 'user.email':
				return DataValue::string( (string) $user->user_email );
			case 'user.roles':
				return DataValue::list_of( array_map( static fn ( string $role ): DataValue => DataValue::string( $role ), array_values( array_filter( $user->roles, 'is_string' ) ) ) );
			case 'user.registered_at':
				$registered = (string) $user->user_registered;

				return '' === $registered || '0000-00-00 00:00:00' === $registered ? DataValue::missing() : DataValue::datetime( str_replace( ' ', 'T', $registered ) . 'Z' );
		}

		return DataValue::missing();
	}

	/**
	 * A text that exists only when it is not empty.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function text( mixed $value ): DataValue {
		return is_string( $value ) && '' !== $value ? DataValue::string( $value ) : DataValue::missing();
	}

	/**
	 * The ID of the event's user entity, or null.
	 *
	 * @param EventEnvelope $event Event.
	 */
	private static function user_id( EventEnvelope $event ): ?int {
		foreach ( $event->entities as $entity ) {
			if ( 'user' === $entity->type ) {
				return $entity->id;
			}
		}

		return null;
	}
}
