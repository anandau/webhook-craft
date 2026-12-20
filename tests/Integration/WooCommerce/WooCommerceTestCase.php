<?php
/**
 * Base of the WooCommerce integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use stdClass;
use WC_Order;
use WC_Product_Simple;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCancelled;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCompleted;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderPaid;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderStatusChanged;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Tests\Integration\IntegrationTestCase;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Synthetic orders through WooCommerce's CRUD, the order triggers, and a dispatcher over them
 * (ADR-0025). No HTTP request is ever made: one is refused and counted.
 *
 * Events are recorded while no flow is enabled, then dispatched by the test's own dispatcher,
 * because the plugin's own hooks also run on this site (with no master key, so they queue
 * nothing for flows they cannot read).
 */
abstract class WooCommerceTestCase extends IntegrationTestCase {

	/**
	 * Vault over synthetic keys.
	 *
	 * @var Vault
	 */
	protected Vault $vault;

	/**
	 * Flow storage.
	 *
	 * @var FlowRepository
	 */
	protected FlowRepository $flows;

	/**
	 * Credential storage.
	 *
	 * @var CredentialRepository
	 */
	protected CredentialRepository $credentials;

	/**
	 * The outbox.
	 *
	 * @var DeliveryRepository
	 */
	protected DeliveryRepository $deliveries;

	/**
	 * The triggers under test, and the post trigger.
	 *
	 * @var TriggerSet
	 */
	protected TriggerSet $set;

	/**
	 * HTTP requests attempted during a test.
	 *
	 * @var int
	 */
	private int $requests = 0;

	protected function setUp(): void {
		parent::setUp();

		$this->vault       = self::vault();
		$this->flows       = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
		$this->credentials = new CredentialRepository( self::wpdb(), $this->vault, new FixedClock() );
		$this->deliveries  = new DeliveryRepository( self::wpdb(), $this->vault, new FixedClock() );
		$clock             = new FixedClock();
		$this->set         = TriggerSet::of( array( new PostPublished( $clock ), new OrderSubmitted( $clock ), new OrderStatusChanged( $clock ), new OrderPaid( $clock ), new OrderCompleted( $clock ), new OrderCancelled( $clock ) ) );

		delete_option( DispatchHealth::OPTION );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
		self::assertSame( 0, $this->requests, 'Nothing is sent.' );

		parent::tearDown();
	}

	/**
	 * Counts and refuses any HTTP request.
	 *
	 * @return \WP_Error
	 */
	public function refuse_http(): \WP_Error {
		++$this->requests;

		return new \WP_Error( 'webhook_craft_test_no_http' );
	}

	/**
	 * The dispatcher under test.
	 */
	protected function dispatcher(): EventDispatcher {
		return new EventDispatcher(
			$this->flows,
			$this->credentials,
			$this->deliveries,
			new FlowCompiler( BuiltinCatalog::create( $this->set ) ),
			$this->set->filters(),
			new FixedClock(),
			new DispatchHealth(),
			'1',
			'en_US',
			new \DateTimeZone( 'UTC' )
		);
	}

	/**
	 * Publishes through the lifecycle (validated against the catalog) and enables a flow.
	 *
	 * @param stdClass $definition Definition.
	 * @param string   $name       Flow name.
	 */
	protected function enabled( stdClass $definition, string $name = 'Order flow' ): int {
		$lifecycle = new FlowLifecycle( $this->flows, $this->credentials, BuiltinCatalog::create( $this->set ), $this->vault );
		$flow      = $this->flows->create( $name, 1 );
		$lifecycle->publish( $flow->id, (string) wp_json_encode( $definition ), 0, 1 );
		$lifecycle->enable( $flow->id, 1, 1 );

		return $flow->id;
	}

	/**
	 * The §16 A pilot flow, for a trigger.
	 *
	 * @param string $trigger_id Trigger ID.
	 * @param object $options    Trigger options.
	 */
	protected static function pilot_flow( string $trigger_id = OrderSubmitted::ID, object $options = new stdClass() ): stdClass {
		$flow = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );
		$flow->trigger->id      = $trigger_id;
		$flow->trigger->options = $options;

		return $flow;
	}

	/**
	 * Every delivery, by ID.
	 *
	 * @return list<DeliveryRecord>
	 */
	protected function all(): array {
		$records = array();
		foreach ( self::column( Schema::DELIVERIES, 'id' ) as $id ) {
			$record = $this->deliveries->find( (int) $id );
			self::assertNotNull( $record );
			$records[] = $record;
		}

		return $records;
	}

	/**
	 * A delivery's frozen body, decoded.
	 *
	 * @param DeliveryRecord $delivery Delivery.
	 * @return array<string, mixed>
	 */
	protected function body( DeliveryRecord $delivery ): array {
		$request = json_decode( $this->deliveries->request( $delivery ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $request );
		$body = json_decode( sodium_base642bin( (string) $request['body_base64'], SODIUM_BASE64_VARIANT_ORIGINAL ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $body );

		return $body;
	}

	/**
	 * A saved simple product.
	 *
	 * @param string $name  Name.
	 * @param string $price Regular price.
	 * @param string $sku   SKU, or empty for none.
	 */
	protected static function product( string $name, string $price, string $sku = '' ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		if ( '' !== $sku ) {
			$product->set_sku( $sku . '-' . wp_generate_password( 6, false ) );
		}
		$product->save();

		return $product;
	}

	/**
	 * The §16 A pilot order: a guest's cash-on-delivery order of two items, with synthetic
	 * billing details and no shipping address, saved in the given status.
	 *
	 * @param string $status Status.
	 */
	protected static function pilot_order( string $status = 'processing' ): WC_Order {
		$order = new WC_Order();
		$order->add_product( self::product( 'Ker Sangri Pickle', '299', 'KSP-250' ), 2 );
		$order->add_product( self::product( 'Lahsun Chutney', '251' ), 1 );
		$order->set_currency( 'INR' );
		$order->set_billing_first_name( 'ramesh' );
		$order->set_billing_last_name( 'sharma' );
		$order->set_billing_phone( '9876543210' );
		$order->set_billing_email( 'customer@example.com' );
		$order->set_billing_city( 'Jodhpur' );
		$order->set_billing_country( 'IN' );
		$order->set_payment_method( 'cod' );
		$order->set_payment_method_title( 'Cash on delivery' );
		$order->calculate_totals( false );
		$order->set_status( $status );
		$order->save();

		return $order;
	}
}
