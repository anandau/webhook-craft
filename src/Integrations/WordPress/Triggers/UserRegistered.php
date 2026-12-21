<?php
/**
 * User registered trigger.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Triggers;

use DateTimeZone;
use InvalidArgumentException;
use WP_User;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\UserSamples;

/**
 * `wp.user.registered` (ARCHITECTURE.md §6.1; ADR-0026).
 *
 * - Fires on `user_register`, once a new user's row and the profile fields WordPress saves
 *   with it exist. That covers sign-up, users added in the admin or through the REST API, and
 *   customers created by WooCommerce. A user updated later does not fire.
 * - The payload is frozen at that moment: fields a plugin writes after the hook (such as names
 *   added in a later step) are not there yet, and follow the flow's missing-value policy.
 * - One event per user: its dedupe key is the user, so a repeated hook queues nothing new.
 */
final class UserRegistered implements TriggerInterface {

	public const ID = 'wp.user.registered';

	/**
	 * Users already emitted in this request.
	 *
	 * @var array<int, true>
	 */
	private array $emitted = array();

	/**
	 * Constructor.
	 *
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct( private readonly ClockInterface $clock ) {
	}

	/**
	 * Definition.
	 */
	public function definition(): TriggerDefinition {
		return new TriggerDefinition(
			self::ID,
			__( 'User registered', 'webhook-craft' ),
			'A new user is created: sign-up, added in the admin or through the REST API, or by a plugin such as WooCommerce. Fields saved after registration are not yet available. Never exposes passwords or sessions.',
			'wp',
			array( 'event', 'site', 'user' ),
			array(
				'type'       => 'object',
				'properties' => array(),
			)
		);
	}

	/**
	 * Attaches the hook.
	 *
	 * @param EventSinkInterface $sink Sink.
	 */
	public function subscribe( EventSinkInterface $sink ): void {
		add_action(
			'user_register',
			function ( mixed $user_id ) use ( $sink ): void {
				$event = $this->event( $user_id );
				if ( null !== $event ) {
					$sink->emit( $event );
				}
			},
			10,
			1
		);
	}

	/**
	 * The event for a new user, or null when the user does not exist.
	 *
	 * @param mixed $user_id User ID from the hook.
	 */
	public function event( mixed $user_id ): ?EventEnvelope {
		if ( ! is_int( $user_id ) || $user_id < 1 || isset( $this->emitted[ $user_id ] ) || ! get_userdata( $user_id ) instanceof WP_User ) {
			return null;
		}
		$this->emitted[ $user_id ] = true;

		return $this->envelope( $user_id, 'user:' . $user_id, false );
	}

	/**
	 * A sample event for previews: a synthetic user, or an existing user.
	 *
	 * @param SampleReference $reference A synthetic sample or a user record.
	 * @throws InvalidArgumentException When the sample is unknown, or the user does not exist.
	 */
	public function sample( SampleReference $reference ): EventEnvelope {
		if ( null !== $reference->fixture_id ) {
			if ( null === UserSamples::fields( $reference->fixture_id ) ) {
				throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
			}

			return $this->envelope( UserSamples::USER_ID, null, true );
		}

		$user = null === $reference->record || 'user' !== $reference->record->type ? null : get_userdata( $reference->record->id );
		if ( ! $user instanceof WP_User ) {
			throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
		}

		return $this->envelope( $user->ID, null, true );
	}

	/**
	 * An event for a user.
	 *
	 * @param int         $user_id    User ID.
	 * @param string|null $dedupe_key Dedupe key.
	 * @param bool        $is_sample  Whether this is a preview sample.
	 */
	private function envelope( int $user_id, ?string $dedupe_key, bool $is_sample ): EventEnvelope {
		return new EventEnvelope(
			wp_generate_uuid4(),
			self::ID,
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'user', $user_id ) ),
			array(),
			$dedupe_key,
			null,
			$is_sample
		);
	}
}
