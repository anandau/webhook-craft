<?php
/**
 * Order data subjects (D68, ADR-0028).
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\SubjectDeliveries;
use WPVibes\WebhookCraft\Infrastructure\Privacy\PrivacyTools;
use WPVibes\WebhookCraft\Infrastructure\Privacy\SiteSubjects;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * An order's subject is its customer, or its guest's billing email, with either order
 * storage; the exporter and eraser find both.
 */
final class OrderPrivacyTest extends WooCommerceTestCase {

	/**
	 * Captures an order's submission and returns its delivery ID.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function captured( \WC_Order $order ): int {
		$event = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		self::assertNotNull( $event );
		( new EventDispatcher( $this->flows, $this->credentials, $this->deliveries, new FlowCompiler( BuiltinCatalog::create( $this->set ) ), $this->set->filters(), new FixedClock(), new DispatchHealth(), '1', 'en_US', new \DateTimeZone( 'UTC' ), FlowRepository::FLOW_PAGE_SIZE, null, new SiteSubjects() ) )->emit( $event );

		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT MAX(id) FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) );
	}

	public function test_a_guest_and_a_customer_order_are_exported_and_erased(): void {
		$this->enabled( self::pilot_flow() );
		$customer = wp_insert_user(
			array(
				'user_login' => 'wc_customer_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'registered@example.com',
			)
		);
		self::assertIsInt( $customer );

		$guest_order = self::pilot_order();
		$owned_order = self::pilot_order();
		$owned_order->set_customer_id( $customer );
		$owned_order->set_billing_email( 'billing-differs@example.com' );
		$owned_order->save();

		$guest = $this->captured( $guest_order );
		$owned = $this->captured( $owned_order );

		self::assertSame( $this->vault->subject_ref( 'email:customer@example.com' ), self::value( Schema::DELIVERIES, 'data_subject_ref', $guest ), 'A guest is the billing email.' );
		self::assertSame( $this->vault->subject_ref( 'user:' . $customer ), self::value( Schema::DELIVERIES, 'data_subject_ref', $owned ), 'A customer is the user, whatever the billing email.' );

		$tools  = new PrivacyTools( new SubjectDeliveries( self::wpdb(), new FixedClock() ), $this->vault );
		$export = $tools->export( 'registered@example.com', 1 );
		self::assertIsArray( $export );
		self::assertCount( 1, $export['data'], 'The registered customer is found by their account email.' );

		foreach ( array( 'customer@example.com', 'registered@example.com' ) as $email ) {
			$erased = $tools->erase( $email, 1 );
			self::assertIsArray( $erased );
			self::assertTrue( $erased['items_removed'] );
		}
		foreach ( array( $guest, $owned ) as $id ) {
			self::assertSame( array( null, null, null, null ), array( self::value( Schema::DELIVERIES, 'request_cipher', $id ), self::value( Schema::DELIVERIES, 'data_subject_ref', $id ), self::value( Schema::DELIVERIES, 'source_type', $id ), self::value( Schema::DELIVERIES, 'source_id', $id ) ) );
		}
	}
}
