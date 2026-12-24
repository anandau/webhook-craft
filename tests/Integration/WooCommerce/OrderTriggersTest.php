<?php
/**
 * Order trigger semantics against WooCommerce.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use RuntimeException;
use stdClass;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Bootstrap\DeferredSink;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCancelled;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCompleted;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderPaid;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderStatusChanged;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingSink;

/**
 * ARCHITECTURE.md §6.1 and 4B criteria 3 and 4.
 */
final class OrderTriggersTest extends WooCommerceTestCase {

	/**
	 * Events recorded by the triggers subscribed in this test, by trigger ID.
	 *
	 * @var RecordingSink
	 */
	private RecordingSink $sink;

	/**
	 * Subscribes fresh instances of every order trigger to a recording sink.
	 */
	private function recording(): void {
		$this->sink = new RecordingSink();
		$clock      = new FixedClock();
		foreach ( array( new OrderSubmitted( $clock ), new OrderStatusChanged( $clock ), new OrderPaid( $clock ), new OrderCompleted( $clock ), new OrderCancelled( $clock ) ) as $trigger ) {
			$trigger->subscribe( $this->sink );
		}
	}

	/**
	 * Recorded events of one trigger.
	 *
	 * @param string $trigger_id Trigger ID.
	 * @return list<EventEnvelope>
	 */
	private function events( string $trigger_id ): array {
		return array_values( array_filter( $this->sink->events, static fn ( EventEnvelope $event ): bool => $trigger_id === $event->trigger_id ) );
	}

	/**
	 * Old and new statuses of events.
	 *
	 * @param array $events Events.
	 * @return list<string>
	 *
	 * @phpstan-param list<EventEnvelope> $events
	 */
	private static function transitions( array $events ): array {
		$status = static fn ( EventEnvelope $event, string $key ): string => isset( $event->context[ $key ] ) && is_string( $event->context[ $key ]->raw() ) ? $event->context[ $key ]->raw() : '-';

		return array_map( static fn ( EventEnvelope $event ): string => $status( $event, 'old_status' ) . '>' . $status( $event, 'new_status' ), $events );
	}

	public function test_submitted_fires_once_per_order_from_either_checkout_and_never_for_drafts(): void {
		$this->recording();

		$classic = self::pilot_order( 'processing' );
		do_action( 'woocommerce_checkout_order_processed', $classic->get_id(), array(), $classic );
		do_action( 'woocommerce_checkout_order_processed', $classic->get_id(), array(), $classic );

		$block = self::pilot_order( 'on-hold' );
		do_action( 'woocommerce_store_api_checkout_order_processed', $block );
		do_action( 'woocommerce_checkout_order_processed', $block->get_id(), array(), $block );

		$draft = self::pilot_order( 'checkout-draft' );
		do_action( 'woocommerce_store_api_checkout_order_processed', $draft );

		$submitted = $this->events( OrderSubmitted::ID );
		self::assertCount( 2, $submitted, 'One event per order in a request; a draft never fires.' );
		self::assertSame( array( $classic->get_id(), $block->get_id() ), array( $submitted[0]->entities[0]->id, $submitted[1]->entities[0]->id ) );
		self::assertSame( 'order:' . $classic->get_id(), $submitted[0]->dedupe_key );
		self::assertSame( array( '->processing', '->on-hold' ), self::transitions( $submitted ) );
		self::assertSame( array(), $this->events( OrderPaid::ID ), 'Submission is not payment.' );
	}

	public function test_a_block_submission_of_a_draft_fires_once_the_order_leaves_the_draft_status(): void {
		$this->recording();

		// WooCommerce 9.0: the block hook sees the draft, and payment moves it to pending after.
		$early = self::pilot_order( 'checkout-draft' );
		do_action( 'woocommerce_store_api_checkout_order_processed', $early );
		self::assertSame( array(), $this->events( OrderSubmitted::ID ), 'Nothing while the order is a draft.' );
		$early->update_status( 'pending' );
		$early->update_status( 'processing' );

		// Later WooCommerce: pending first, then the hook.
		$late = self::pilot_order( 'checkout-draft' );
		$late->update_status( 'pending' );
		do_action( 'woocommerce_store_api_checkout_order_processed', $late );
		$late->update_status( 'processing' );

		// A draft that leaves the draft status without a checkout submission does not fire.
		$other = self::pilot_order( 'checkout-draft' );
		$other->update_status( 'pending' );

		$submitted = $this->events( OrderSubmitted::ID );
		self::assertSame( array( $early->get_id(), $late->get_id() ), array_map( static fn ( EventEnvelope $event ): int => $event->entities[0]->id, $submitted ) );
		self::assertSame( array( '->pending', '->pending' ), self::transitions( $submitted ) );
	}

	public function test_a_repeated_submission_queues_one_delivery_per_flow(): void {
		$order = self::pilot_order();
		$first = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		$again = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		self::assertNotNull( $first );
		self::assertNotNull( $again );
		self::assertNotSame( $first->event_id, $again->event_id, 'A later request is a new event.' );

		$one = $this->enabled( self::pilot_flow(), 'Pilot' );
		$two = $this->enabled( self::pilot_flow(), 'Copy' );

		$this->dispatcher()->emit( $first );
		$this->dispatcher()->emit( $again );

		$deliveries = $this->all();
		self::assertCount( 2, $deliveries, 'Each flow gets one delivery for the order.' );
		self::assertSame( array( $one, $two ), array_map( static fn ( DeliveryRecord $delivery ): int => $delivery->flow_id, $deliveries ) );
		self::assertSame( array( 'order', $order->get_id() ), array( $deliveries[0]->source_type, $deliveries[0]->source_id ) );
	}

	public function test_status_changes_carry_the_hook_statuses_and_repeat(): void {
		$order = self::pilot_order( 'pending' );
		$this->recording();

		$order->update_status( 'processing' );
		$order->update_status( 'on-hold' );
		$order->update_status( 'processing' );
		$order->update_status( 'on-hold' );
		$order->update_status( 'completed' );
		$order->update_status( 'cancelled' );
		$order->set_status( 'cancelled' );
		$order->save();

		self::assertSame( array( 'pending>processing', 'processing>on-hold', 'on-hold>processing', 'processing>on-hold', 'on-hold>completed', 'completed>cancelled' ), self::transitions( $this->events( OrderStatusChanged::ID ) ), 'Each real transition, also repeated; no event without a change.' );
		self::assertSame( array( 'on-hold>completed' ), self::transitions( $this->events( OrderCompleted::ID ) ) );
		self::assertSame( array( 'completed>cancelled' ), self::transitions( $this->events( OrderCancelled::ID ) ) );
		self::assertSame( array(), $this->events( OrderPaid::ID ), 'A manual move to processing is not a payment.' );
		foreach ( $this->events( OrderStatusChanged::ID ) as $event ) {
			self::assertNull( $event->dedupe_key, 'No permanent order-and-status dedupe.' );
		}
	}

	public function test_a_failed_payment_is_a_status_change_only_and_a_retry_is_another(): void {
		$order = self::pilot_order( 'pending' );
		$this->recording();

		$order->update_status( 'failed' );
		$order->update_status( 'pending' );
		$order->update_status( 'failed' );

		self::assertSame( array( 'pending>failed', 'failed>pending', 'pending>failed' ), self::transitions( $this->events( OrderStatusChanged::ID ) ), 'Each move to and from failed, also repeated.' );
		self::assertSame( array(), $this->events( OrderPaid::ID ), 'A failed payment is not a payment.' );
		self::assertSame( array(), $this->events( OrderCancelled::ID ), 'Failed is not cancelled.' );
		self::assertSame( array(), $this->events( OrderCompleted::ID ) );
	}

	public function test_from_and_to_selectors(): void {
		$trigger = new OrderStatusChanged( new FixedClock() );
		$order   = self::pilot_order( 'pending' );
		$event   = $trigger->event( $order, 'pending', 'processing' );
		self::assertNotNull( $event );

		$options = static fn ( array $selectors ): DataValue => DataValue::object_of( array_map( static fn ( array $statuses ): DataValue => DataValue::list_of( array_map( array( DataValue::class, 'string' ), $statuses ) ), $selectors ) );

		self::assertTrue( $trigger->accepts( $event, DataValue::object_of( array() ) ) );
		self::assertTrue( $trigger->accepts( $event, $options( array( 'to' => array( 'processing', 'completed' ) ) ) ) );
		self::assertTrue( $trigger->accepts( $event, $options( array( 'from' => array( 'wc-pending' ) ) ) ), 'The wc- prefix is accepted.' );
		self::assertFalse( $trigger->accepts( $event, $options( array( 'to' => array( 'completed' ) ) ) ) );
		self::assertFalse(
			$trigger->accepts(
				$event,
				$options(
					array(
						'from' => array( 'on-hold' ),
						'to'   => array( 'processing' ),
					)
				)
			)
		);
		self::assertNull( $trigger->event( $order, 'pending', 'pending' ) );
		self::assertNull( $trigger->event( $order, 'pending', 'checkout-draft' ) );
		self::assertNotNull( $trigger->event( $order, 'checkout-draft', 'processing' ), 'A block checkout leaving its draft is a real transition.' );

		$flow_options       = new stdClass();
		$flow_options->to   = array( 'completed' );
		$flow_options->from = array( 'processing' );
		$this->enabled( self::pilot_flow( OrderStatusChanged::ID, $flow_options ) );

		$this->dispatcher()->emit( $event );
		self::assertSame( array(), $this->all(), 'An unselected transition writes nothing.' );

		$selected = $trigger->event( $order, 'processing', 'completed' );
		self::assertNotNull( $selected );
		$this->dispatcher()->emit( $selected );
		self::assertCount( 1, $this->all() );
	}

	public function test_paid_comes_from_payment_completion_only(): void {
		$order = self::pilot_order( 'pending' );
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->recording();

		$order->payment_complete( 'synthetic-transaction' );
		$order->payment_complete( 'synthetic-transaction' );

		$paid = $this->events( OrderPaid::ID );
		self::assertCount( 1, $paid, 'WooCommerce completes a payment once.' );
		self::assertSame( $order->get_id(), $paid[0]->entities[0]->id );
		self::assertSame( array( 'pending>processing' ), self::transitions( $this->events( OrderStatusChanged::ID ) ) );
	}

	public function test_matching_flows_of_different_triggers_are_independent(): void {
		$order = self::pilot_order( 'pending' );
		$this->recording();
		$order->update_status( 'completed' );
		$changed   = $this->events( OrderStatusChanged::ID );
		$completed = $this->events( OrderCompleted::ID );
		self::assertCount( 1, $changed );
		self::assertCount( 1, $completed );

		$this->enabled( self::pilot_flow( OrderStatusChanged::ID ), 'Any change' );
		$this->enabled( self::pilot_flow( OrderCompleted::ID ), 'Completed' );
		$this->dispatcher()->emit( $changed[0] );
		$this->dispatcher()->emit( $completed[0] );

		$deliveries = $this->all();
		self::assertCount( 2, $deliveries, 'One delivery for each trigger’s flow.' );
		self::assertSame( array( OrderStatusChanged::ID, OrderCompleted::ID ), array_map( static fn ( DeliveryRecord $delivery ): string => $delivery->trigger_id, $deliveries ) );
	}

	public function test_a_failing_capture_never_breaks_the_order(): void {
		$health = new DispatchHealth();
		$sink   = new DeferredSink(
			static function (): never {
				throw new RuntimeException( 'Synthetic failure with customer@example.com' );
			},
			$health
		);
		( new OrderStatusChanged( new FixedClock() ) )->subscribe( $sink );
		( new OrderSubmitted( new FixedClock() ) )->subscribe( $sink );

		$order = self::pilot_order( 'pending' );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
		$order->update_status( 'processing' );

		$reloaded = wc_get_order( $order->get_id() );
		self::assertInstanceOf( \WC_Order::class, $reloaded );
		self::assertSame( 'processing', $reloaded->get_status(), 'The order is saved.' );

		$recorded = DispatchHealth::read();
		self::assertGreaterThanOrEqual( 2, $recorded['failures'] );
		self::assertSame( 'webhook_craft_dispatch_failed', $recorded['last_code'], 'Only a safe code is kept.' );
		self::assertStringNotContainsString( 'example.com', (string) wp_json_encode( $recorded ) );
	}
}
