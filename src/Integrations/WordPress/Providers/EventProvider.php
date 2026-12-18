<?php
/**
 * Event data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Providers;

use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * `event.*` (ARCHITECTURE.md §6.2): facts of the event itself. The old and new statuses are
 * missing for triggers that have none.
 */
final class EventProvider implements DataProviderInterface {

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'event',
			__( 'Event', 'webhook-craft' ),
			array(
				new FieldDefinition( 'event.id', __( 'Event ID', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'event.type', __( 'Event type', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'event.occurred_at', __( 'Occurred at', 'webhook-craft' ), ValueType::DATETIME, false, $standard ),
				new FieldDefinition( 'event.old_status', __( 'Old status', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'event.new_status', __( 'New status', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			)
		);
	}

	/**
	 * Every event is supported.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return true;
	}

	/**
	 * Resolves a field.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		$event = $context->event;

		return match ( $field_id ) {
			'event.id'          => DataValue::string( $event->event_id ),
			'event.type'        => DataValue::string( $event->trigger_id ),
			'event.occurred_at' => DataValue::datetime( $event->occurred_at_rfc3339() ),
			'event.old_status'  => self::status( $event, 'old_status' ),
			'event.new_status'  => self::status( $event, 'new_status' ),
			default             => DataValue::missing(),
		};
	}

	/**
	 * A status from the event context, or missing.
	 *
	 * @param EventEnvelope $event Event.
	 * @param string        $key   Context key.
	 */
	private static function status( EventEnvelope $event, string $key ): DataValue {
		$value = $event->context[ $key ] ?? null;

		return null !== $value && ValueType::STRING === $value->type() ? $value : DataValue::missing();
	}
}
