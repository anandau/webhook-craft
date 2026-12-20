<?php
/**
 * Base of the WooCommerce order triggers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers;

use DateTimeZone;
use InvalidArgumentException;
use Throwable;
use WC_Order;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Samples\OrderSamples;

/**
 * Shared behaviour of the order triggers (ARCHITECTURE.md §6.1, ADR-0025).
 *
 * - An event names the order and carries the old and new statuses from the hook, never from
 *   a later lookup. No order data is read here: the order provider reads it when flows are
 *   prepared, and nothing is sent from the hook.
 * - A `checkout-draft` order never fires.
 * - A failure while building an event is contained, so it can never break the order.
 */
abstract class OrderTrigger implements TriggerInterface {

	/**
	 * Status of block-checkout drafts, which are not orders yet.
	 */
	public const DRAFT = 'checkout-draft';

	/**
	 * Providers in scope of every order trigger.
	 */
	protected const PROVIDERS = array( 'event', 'site', 'order' );

	/**
	 * Constructor.
	 *
	 * @param ClockInterface $clock Clock.
	 */
	public function __construct( protected readonly ClockInterface $clock ) {
	}

	/**
	 * Trigger ID.
	 */
	abstract public function id(): string;

	/**
	 * Translated label.
	 */
	abstract protected function label(): string;

	/**
	 * Machine-stable description of the event semantics.
	 */
	abstract protected function description(): string;

	/**
	 * The old and new statuses a sample event carries for an order in the given status.
	 *
	 * @param string $status The sample order's status.
	 * @return array{0: string|null, 1: string|null}
	 */
	abstract protected function sample_statuses( string $status ): array;

	/**
	 * JSON Schema of the trigger options.
	 *
	 * @return array<string, mixed>
	 */
	protected function options_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(),
		);
	}

	/**
	 * Definition.
	 */
	public function definition(): TriggerDefinition {
		return new TriggerDefinition( $this->id(), $this->label(), $this->description(), 'woocommerce', self::PROVIDERS, $this->options_schema() );
	}

	/**
	 * Emits an event built by `$build`, containing any failure so the order is never broken.
	 *
	 * @param EventSinkInterface               $sink  Sink.
	 * @param callable(): (EventEnvelope|null) $build Builds the event, or null when it does not fire.
	 */
	protected static function emit_safely( EventSinkInterface $sink, callable $build ): void {
		try {
			$event = $build();
		} catch ( Throwable ) {
			return;
		}

		if ( null !== $event ) {
			$sink->emit( $event );
		}
	}

	/**
	 * The order from a hook argument: an order object or an ID.
	 *
	 * @param mixed $order Order or ID.
	 */
	protected static function order( mixed $order ): ?WC_Order {
		if ( ! $order instanceof WC_Order ) {
			$order = is_int( $order ) || ( is_string( $order ) && 1 === preg_match( '/^[1-9][0-9]*\z/', $order ) ) ? wc_get_order( (int) $order ) : null;
		}

		return $order instanceof WC_Order && $order->get_id() > 0 ? $order : null;
	}

	/**
	 * A status string as the event carries it.
	 *
	 * @param mixed $status Status from the hook.
	 */
	protected static function status( mixed $status ): ?string {
		if ( ! is_string( $status ) || '' === $status ) {
			return null;
		}

		return substr( str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status, 0, 40 );
	}

	/**
	 * An event for an order.
	 *
	 * @param int         $order_id   Order ID.
	 * @param string|null $old_status Old status, when the event has one.
	 * @param string|null $new_status New status, when the event has one.
	 * @param string|null $dedupe_key Dedupe key, or null for one delivery per event.
	 * @param bool        $is_sample  Whether this is a preview sample.
	 */
	protected function envelope( int $order_id, ?string $old_status, ?string $new_status, ?string $dedupe_key = null, bool $is_sample = false ): EventEnvelope {
		$context = array();
		if ( null !== $old_status ) {
			$context['old_status'] = DataValue::string( $old_status );
		}
		if ( null !== $new_status ) {
			$context['new_status'] = DataValue::string( $new_status );
		}

		return new EventEnvelope(
			wp_generate_uuid4(),
			$this->id(),
			$this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'order', $order_id ) ),
			$context,
			$dedupe_key,
			null,
			$is_sample
		);
	}

	/**
	 * A sample event for previews: the synthetic order, or an existing order that is not a
	 * checkout draft. The caller checks that the user may edit that order.
	 *
	 * @param SampleReference $reference A synthetic sample or an order record.
	 * @throws InvalidArgumentException When the sample is unknown or the order unavailable.
	 */
	public function sample( SampleReference $reference ): EventEnvelope {
		if ( null !== $reference->fixture_id ) {
			$fields = OrderSamples::fields( $reference->fixture_id );
			$status = null === $fields || ! isset( $fields['order.status'] ) ? null : $fields['order.status']->raw();
			if ( ! is_string( $status ) ) {
				throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
			}
			list( $old, $new ) = $this->sample_statuses( $status );

			return $this->envelope( OrderSamples::ORDER_ID, $old, $new, null, true );
		}

		$order = null === $reference->record || 'order' !== $reference->record->type ? null : self::order( $reference->record->id );
		if ( null === $order || self::DRAFT === $order->get_status() ) {
			throw new InvalidArgumentException( 'webhook_craft_sample_unavailable' );
		}
		list( $old, $new ) = $this->sample_statuses( $order->get_status() );

		return $this->envelope( $order->get_id(), $old, $new, null, true );
	}
}
