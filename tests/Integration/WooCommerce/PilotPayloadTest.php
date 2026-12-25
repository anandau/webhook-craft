<?php
/**
 * The §16 A pilot payload, previews and order samples against WooCommerce.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Integrations\WooCommerce\OrderAccess;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Samples\OrderSamples;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Rest\Routes;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * 4B criteria 1, 2, 5 and 6, and the pilot payload of ARCHITECTURE.md §16 A from a real order.
 */
final class PilotPayloadTest extends WooCommerceTestCase {

	private const TEST_NAMESPACE = 'webhook-craft-woo-test/v1';

	/**
	 * The current test's vault, for the test routes.
	 *
	 * @var Vault|null
	 */
	private static ?Vault $routes_vault = null;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		// The routes are registered once; each test has a fresh vault, which they read here.
		self::$routes_vault = $this->vault;
		if ( ! isset( rest_get_server()->get_routes()[ '/' . self::TEST_NAMESPACE . '/flows' ] ) ) {
			( new Routes( static fn () => Plugin::rest_services( self::$routes_vault ), self::TEST_NAMESPACE ) )->routes();
		}
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'synthetic-' . wp_generate_password( 10, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => wp_generate_password( 10, false ) . '@example.com',
				'role'       => $role,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}

	/**
	 * Calls a test route.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 */
	private static function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . self::TEST_NAMESPACE . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Response data.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	private static function data( WP_REST_Response $response ): array {
		$data = $response->get_data();
		self::assertIsArray( $data );

		return $data;
	}

	/**
	 * Previews the pilot flow.
	 *
	 * @param array<string, mixed> $sample Sample.
	 * @param bool                 $reveal Whether to ask for personal values.
	 */
	private static function preview( array $sample, bool $reveal = false ): WP_REST_Response {
		return self::call(
			'POST',
			'/preview',
			array(
				'definition' => PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ),
				'sample'     => $sample,
				'reveal'     => $reveal,
			)
		);
	}

	/**
	 * The trace entries of a preview that show a formatting step's value.
	 *
	 * @param array<string, mixed> $preview Preview response data.
	 * @return list<array<string, mixed>>
	 */
	private static function step_values( array $preview ): array {
		$trace = $preview['trace'] ?? array();
		self::assertIsArray( $trace );

		return array_values(
			array_filter(
				$trace,
				static fn ( $entry ): bool => is_array( $entry ) && 'transform.applied' === ( $entry['step'] ?? null ) && is_array( $entry['attributes'] ?? null ) && array_key_exists( 'preview', $entry['attributes'] )
			)
		);
	}

	/**
	 * The expected §16 A payload.
	 *
	 * @return array<string, mixed>
	 */
	private static function expected(): array {
		$expected = json_decode( PilotCatalog::fixture( 'tests/Fixtures/expected/order-pilot.payload.json' ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $expected );

		return $expected;
	}

	public function test_the_integration_loads_and_declares_compatibility(): void {
		self::assertNull( WooCommerceSupport::unavailable_reason() );
		self::assertSame( WooCommerceSupport::TRIGGER_IDS, array_values( array_diff( array_keys( TriggerSet::for_site( new FixedClock() )->triggers ), array( 'wp.post.published', 'wp.post.updated', 'wp.user.registered', 'wp.comment.approved' ) ) ) );

		$catalog = self::data( self::call( 'GET', '/catalog' ) );
		self::assertSame( array(), $catalog['unavailable_triggers'] );
		self::assertContains( 'order', array_column( $catalog['providers'], 'id' ) );
		self::assertSame( OrderSamples::labels(), $catalog['samples'][ OrderSubmitted::ID ] );

		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$plugins = FeaturesUtil::get_compatible_plugins_for_feature( $feature );
			self::assertContains( plugin_basename( WEBHOOK_CRAFT_FILE ), $plugins['compatible'], $feature );
		}
	}

	public function test_a_real_pilot_order_queues_the_section_16_a_payload(): void {
		$order = self::pilot_order();
		$event = ( new OrderSubmitted( new FixedClock() ) )->event( $order );
		self::assertNotNull( $event );

		$this->enabled( self::pilot_flow() );
		$this->dispatcher()->emit( $event );

		$deliveries = $this->all();
		self::assertCount( 1, $deliveries );
		$expected                 = self::expected();
		$expected['order_number'] = (string) $order->get_order_number();
		self::assertSame( $expected, $this->body( $deliveries[0] ) );
	}

	public function test_the_synthetic_order_previews_the_section_16_a_payload(): void {
		$preview = self::data( self::preview( array( 'synthetic' => OrderSamples::PILOT ) ) );
		self::assertSame( array( true, true, false ), array( $preview['valid'], $preview['matched'], $preview['redacted'] ), (string) wp_json_encode( $preview['errors'] ) );
		self::assertSame( self::expected(), json_decode( (string) $preview['payload_json'], true, 512, JSON_THROW_ON_ERROR ) );
		self::assertSame( array(), $this->all(), 'A preview writes no delivery.' );

		// Made-up sample data shows each formatting step's result, personal ones too (ADR-0014 §5).
		$values = self::step_values( $preview );
		self::assertNotSame( array(), $values );
		self::assertContains( 'personal', array_column( array_column( $values, 'attributes' ), 'sensitivity' ) );
	}

	public function test_a_real_order_sample_needs_order_editing_and_reveal_for_personal_values(): void {
		$order  = self::pilot_order();
		$draft  = self::pilot_order( 'checkout-draft' );
		$record = array(
			'type' => 'order',
			'id'   => $order->get_id(),
		);

		$samples = self::data( self::call( 'GET', '/samples', array( 'trigger' => OrderSubmitted::ID ) ) )['items'];
		self::assertSame( array( 'synthetic', OrderSamples::PILOT ), array( $samples[0]['kind'], $samples[0]['id'] ) );
		self::assertContains( $order->get_id(), array_column( $samples, 'id' ) );
		self::assertNotContains( $draft->get_id(), array_column( $samples, 'id' ), 'Drafts are not samples.' );
		self::assertStringNotContainsString( 'ramesh', (string) wp_json_encode( $samples ), 'Labels hold no personal data.' );

		$withheld = self::data( self::preview( $record ) );
		self::assertSame( array( true, true, null ), array( $withheld['matched'] ?? null, $withheld['redacted'] ?? null, $withheld['payload_json'] ?? null ), (string) wp_json_encode( array_intersect_key( $withheld, array_flip( array( 'code', 'valid', 'matched', 'errors' ) ) ) ) );

		$revealed = self::data( self::preview( $record, true ) );
		self::assertFalse( $revealed['redacted'] );
		self::assertStringContainsString( '+919876543210', (string) $revealed['payload_json'] );

		// A real order never shows a step's value, even when the payload is revealed (D8).
		foreach ( array( $withheld, $revealed ) as $preview ) {
			self::assertSame( array(), self::step_values( $preview ) );
			self::assertStringNotContainsString( '9876543210', (string) wp_json_encode( $preview['trace'] ?? array() ) );
		}

		$draft_preview = self::preview(
			array(
				'type' => 'order',
				'id'   => $draft->get_id(),
			)
		);
		self::assertSame( 403, $draft_preview->get_status() );

		// A user who may manage flows but not edit orders cannot use the order.
		$editor = self::user( 'editor' );
		( new \WP_User( $editor ) )->add_cap( Capabilities::MANAGE_FLOWS );
		wp_set_current_user( $editor );
		$denied = self::preview( $record );
		self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $denied->get_status(), self::data( $denied )['code'] ?? null ) );
		self::assertNotContains( $order->get_id(), array_column( self::data( self::call( 'GET', '/samples', array( 'trigger' => OrderSubmitted::ID ) ) )['items'], 'id' ) );

		// A shop manager may.
		$manager = self::user( 'shop_manager' );
		( new \WP_User( $manager ) )->add_cap( Capabilities::MANAGE_FLOWS );
		wp_set_current_user( $manager );
		self::assertSame( 200, self::preview( $record )->get_status() );
	}

	public function test_an_order_denied_to_the_user_is_neither_listed_nor_usable(): void {
		$allowed = self::pilot_order();
		$denied  = self::pilot_order();
		$flow    = $this->enabled( self::pilot_flow() );

		// The broad capabilities stay; the store denies one order, as a role plugin might.
		$manager = self::user( 'shop_manager' );
		( new \WP_User( $manager ) )->add_cap( Capabilities::MANAGE_FLOWS );
		( new \WP_User( $manager ) )->add_cap( Capabilities::SEND_TESTS );
		wp_set_current_user( $manager );
		// WordPress maps the order type's meta capability to `edit_post` before the filter runs.
		$deny = static fn ( array $caps, string $cap, int $user_id, array $args ): array => in_array( $cap, array( 'edit_shop_order', 'edit_post' ), true ) && $user_id === $manager && array( $denied->get_id() ) === array_slice( $args, 0, 1 ) ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 10, 4 );

		try {
			self::assertTrue( current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_others_shop_orders' ) );
			self::assertFalse( OrderAccess::can_use( $denied->get_id() ) );
			self::assertTrue( OrderAccess::can_use( $allowed->get_id() ) );

			$listed = array_column( self::data( self::call( 'GET', '/samples', array( 'trigger' => OrderSubmitted::ID ) ) )['items'], 'id' );
			self::assertContains( $allowed->get_id(), $listed );
			self::assertNotContains( $denied->get_id(), $listed, 'A denied order is not listed.' );

			$record  = static fn ( WC_Order $order ): array => array(
				'type' => 'order',
				'id'   => $order->get_id(),
			);
			$preview = self::preview( $record( $denied ), true );
			self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $preview->get_status(), self::data( $preview )['code'] ?? null ) );
			self::assertSame( 200, self::preview( $record( $allowed ) )->get_status() );

			$send    = static fn ( WC_Order $order ): WP_REST_Response => self::call(
				'POST',
				'/test-deliveries',
				array(
					'flow_id' => $flow,
					'confirm' => true,
					'sample'  => $record( $order ),
				)
			);
			$refused = $send( $denied );
			self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $refused->get_status(), self::data( $refused )['code'] ?? null ) );
			self::assertSame( array(), $this->all(), 'Nothing is queued for a denied order.' );
			$queued = $send( $allowed );
			self::assertSame( 202, $queued->get_status(), (string) wp_json_encode( self::data( $queued )['code'] ?? null ) );
			self::assertCount( 1, $this->all() );
		} finally {
			remove_filter( 'map_meta_cap', $deny, 10 );
		}
	}

	public function test_health_reports_the_active_integration(): void {
		$health = self::data( self::call( 'GET', '/health' ) );
		self::assertSame(
			array(
				'version'     => WooCommerceSupport::version(),
				'unavailable' => null,
			),
			$health['integrations']['woocommerce']
		);
	}
}
