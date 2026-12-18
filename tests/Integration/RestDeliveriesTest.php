<?php
/**
 * Integration tests for the delivery routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Execution\FrozenRequest;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Rest\RestServices;
use WPVibes\WebhookCraft\Rest\Routes;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * `webhook-craft/v1` delivery history, cancel, replay and test sends (ARCHITECTURE.md §13,
 * §14.3; D37; ADR-0021). The routes run under a test namespace with a vault over a synthetic
 * key, on a site that may not send: everything is queued and nothing is sent. WordPress HTTP is
 * short-circuited and must stay unused.
 */
final class RestDeliveriesTest extends IntegrationTestCase {

	private const TEST_NAMESPACE = 'webhook-craft-deliveries-test/v1';

	/**
	 * The vault behind the test routes.
	 *
	 * @var Vault|null
	 */
	private static ?Vault $test_vault = null;

	/**
	 * Services that replace the test routes' own for one test.
	 *
	 * @var RestServices|null
	 */
	private static ?RestServices $services = null;

	/**
	 * Requests WordPress HTTP was asked to make.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::$test_vault ??= self::vault();
		$vault              = self::$test_vault;

		if ( ! isset( rest_get_server()->get_routes()[ '/' . self::TEST_NAMESPACE . '/deliveries' ] ) ) {
			( new Routes( static fn () => self::$services ?? Plugin::rest_services( $vault ), self::TEST_NAMESPACE ) )->routes();
		}

		add_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		self::$services = null;
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http_calls, 'No request is ever sent.' );
		parent::tearDown();
	}

	/**
	 * Counts and refuses any HTTP request.
	 */
	public function no_http(): \WP_Error {
		++$this->http_calls;

		return new \WP_Error( 'webhook_craft_test_no_http', 'No HTTP in tests.' );
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 * @throws \RuntimeException When the user cannot be created.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_' . $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		if ( ! is_int( $id ) ) {
			throw new \RuntimeException( 'Creating a test user failed.' );
		}

		return $id;
	}

	/**
	 * Runs a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route below the namespace.
	 * @param array<string, mixed> $params Parameters: query for GET, JSON body otherwise.
	 * @param string               $prefix Namespace.
	 */
	private static function call( string $method, string $route, array $params = array(), string $prefix = self::TEST_NAMESPACE ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . $prefix . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * The response data as an array.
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
	 * The response's status and error code.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array{int, string}
	 */
	private static function failure( WP_REST_Response $response ): array {
		$data = self::data( $response );

		return array( $response->get_status(), is_string( $data['code'] ?? null ) ? $data['code'] : '' );
	}

	/**
	 * A published flow sending the pilot definition, enabled or not.
	 *
	 * @param bool $enabled Whether to enable it.
	 */
	private static function flow( bool $enabled ): int {
		$services = Plugin::rest_services( self::$test_vault );
		$flow     = $services->flows->create( 'Flow ' . wp_generate_password( 6, false ), 1 );
		$services->lifecycle->publish( $flow->id, PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' ), 0, 1 );
		if ( $enabled ) {
			$services->lifecycle->enable( $flow->id, 1, 1 );
		}

		return $flow->id;
	}

	/**
	 * Queues a test send and returns its ID.
	 *
	 * @param int $flow_id Flow.
	 */
	private static function test_send( int $flow_id ): int {
		$response = self::call(
			'POST',
			'/test-deliveries',
			array(
				'flow_id' => $flow_id,
				'confirm' => true,
			)
		);
		self::assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) self::data( $response )['id'];
	}

	/**
	 * A live delivery of a flow with the frozen request a test send planned, in a state.
	 *
	 * @param int    $flow_id Flow.
	 * @param string $status  State.
	 */
	private static function live( int $flow_id, string $status ): DeliveryRecord {
		// Now, as the routes write: the flow list counts the last days only.
		$outbox = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new SystemClock() );
		$test   = $outbox->find( self::test_send( $flow_id ) );
		self::assertNotNull( $test );

		$services = Plugin::rest_services( self::$test_vault );
		$flow     = $services->flows->find( $flow_id );
		self::assertNotNull( $flow );

		list( $live ) = $outbox->enqueue( new DeliverySource( $services->flows->active_revision( $flow ), wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ) ), $outbox->request( $test ), null, 'safe_only', 5 );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'status' => $status ), array( 'id' => $live->id ) );

		$read = $outbox->find( $live->id );
		self::assertNotNull( $read );

		return $read;
	}

	public function test_each_route_needs_its_capabilities(): void {
		$routes = array(
			array( 'GET', '/deliveries', array( Capabilities::VIEW_LOGS ) ),
			array( 'GET', '/deliveries/1', array( Capabilities::VIEW_LOGS ) ),
			array( 'POST', '/deliveries/1/cancel', array( Capabilities::REPLAY ) ),
			array( 'POST', '/deliveries/1/replay', array( Capabilities::REPLAY ) ),
			array( 'POST', '/test-deliveries', array( Capabilities::SEND_TESTS, Capabilities::MANAGE_FLOWS ) ),
		);
		$params = array(
			'confirm' => true,
			'flow_id' => 1,
		);

		$user = new \WP_User( self::user( 'editor' ) );
		foreach ( Capabilities::all() as $capability ) {
			$user->add_cap( $capability );
		}

		foreach ( array( Routes::NAMESPACE, self::TEST_NAMESPACE ) as $prefix ) {
			foreach ( $routes as list( $method, $route, $capabilities ) ) {
				wp_set_current_user( 0 );
				self::assertSame( 401, self::call( $method, $route, $params, $prefix )->get_status(), "Logged out: $method $route" );

				foreach ( $capabilities as $capability ) {
					$user->remove_cap( $capability );
					wp_set_current_user( $user->ID );
					self::assertSame( 403, self::call( $method, $route, $params, $prefix )->get_status(), "Without $capability: $method $route" );
					$user->add_cap( $capability );
				}
			}
		}

		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) ) );
	}

	public function test_a_test_send_queues_the_published_revision_once(): void {
		$flow_id = self::flow( false );

		self::assertSame( array( 400, 'rest_missing_callback_param' ), self::failure( self::call( 'POST', '/test-deliveries', array( 'flow_id' => $flow_id ) ) ) );
		self::assertSame(
			array( 400, 'webhook_craft_confirmation_required' ),
			self::failure(
				self::call(
					'POST',
					'/test-deliveries',
					array(
						'flow_id' => $flow_id,
						'confirm' => false,
					)
				)
			)
		);

		$outbox = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new FixedClock() );
		$test   = $outbox->find( self::test_send( $flow_id ) );
		self::assertNotNull( $test );
		self::assertSame( array( true, DeliveryRecord::QUEUED, 1, null ), array( $test->is_test, $test->status, $test->max_attempts, $test->credential_id ), 'D37: one attempt of a disabled flow.' );
		self::assertSame( 'https://example.com/content-index', FrozenRequest::decode( $outbox->request( $test ) )->url );

		$unpublished = Plugin::rest_services( self::$test_vault )->flows->create( 'Draft only', 1 );
		self::assertSame(
			array( 409, 'webhook_craft_flow_not_published' ),
			self::failure(
				self::call(
					'POST',
					'/test-deliveries',
					array(
						'flow_id' => $unpublished->id,
						'confirm' => true,
					)
				)
			)
		);
		self::assertSame(
			array( 404, 'webhook_craft_flow_not_found' ),
			self::failure(
				self::call(
					'POST',
					'/test-deliveries',
					array(
						'flow_id' => 999999,
						'confirm' => true,
					)
				)
			)
		);
		self::assertSame(
			array( 403, 'webhook_craft_sample_not_authorized' ),
			self::failure(
				self::call(
					'POST',
					'/test-deliveries',
					array(
						'flow_id' => $flow_id,
						'confirm' => true,
						'sample'  => array(
							'type' => 'post',
							'id'   => 999999,
						),
					)
				)
			),
			'A record sample needs read access to it.'
		);
	}

	public function test_history_lists_and_details_without_values(): void {
		$flow_id = self::flow( true );
		$test_id = self::test_send( $flow_id );
		$live    = self::live( $flow_id, DeliveryRecord::DELIVERED );

		$all = self::call( 'GET', '/deliveries', array( 'per_page' => 1 ) );
		self::assertSame( array( '3', '3' ), array( $all->get_headers()['X-WP-Total'], $all->get_headers()['X-WP-TotalPages'] ) );
		self::assertSame( array( $live->id ), array_column( self::data( $all )['items'], 'id' ), 'Newest first.' );

		$tests = self::data( self::call( 'GET', '/deliveries', array( 'kind' => 'test' ) ) );
		$lives = self::data( self::call( 'GET', '/deliveries', array( 'kind' => 'live' ) ) );
		self::assertSame( array( 2, array( $live->id ) ), array( $tests['total'], array_column( $lives['items'], 'id' ) ) );
		self::assertSame( array( $live->id ), array_column( self::data( self::call( 'GET', '/deliveries', array( 'status' => DeliveryRecord::DELIVERED ) ) )['items'], 'id' ) );
		self::assertSame( 400, self::call( 'GET', '/deliveries', array( 'status' => 'sent' ) )->get_status() );

		$outbox = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new FixedClock() );
		$body   = FrozenRequest::decode( $outbox->request( $live ) )->body ?? '';
		self::assertNotSame( '', $body );

		$detail = self::data( self::call( 'GET', '/deliveries/' . $test_id ) );
		self::assertSame( array( true, 'https://example.com/…', 'POST', strlen( $body ) ), array( $detail['is_test'], $detail['request']['url_masked'], $detail['request']['method'], $detail['request']['body_bytes'] ) );
		self::assertSame( 'webhook_craft_delivery_not_replayable', $detail['replay']['blocker'], 'A test send is not replayed.' );

		$text = (string) wp_json_encode( array( $all->get_data(), $tests, $lives, $detail, self::data( self::call( 'GET', '/deliveries/' . $live->id ) ) ) );
		self::assertStringNotContainsString( 'content-index', $text, 'No URL path.' );
		self::assertStringNotContainsString( $body, $text, 'No body.' );
		self::assertStringNotContainsString( $live->idempotency_key, $text, 'No idempotency key.' );

		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), self::failure( self::call( 'GET', '/deliveries/999999' ) ) );
	}

	public function test_cancelling_a_waiting_delivery(): void {
		$flow_id = self::flow( true );
		$queued  = self::live( $flow_id, DeliveryRecord::QUEUED );
		$sending = self::live( $flow_id, DeliveryRecord::SENDING );
		$confirm = array( 'confirm' => true );

		self::assertSame( array( 400, 'webhook_craft_confirmation_required' ), self::failure( self::call( 'POST', '/deliveries/' . $queued->id . '/cancel', array( 'confirm' => false ) ) ) );

		$cancelled = self::call( 'POST', '/deliveries/' . $queued->id . '/cancel', $confirm );
		self::assertSame( array( 200, DeliveryRecord::CANCELLED ), array( $cancelled->get_status(), self::data( $cancelled )['status'] ) );
		self::assertSame( 'webhook_craft_cancelled_by_admin', self::data( self::call( 'GET', '/deliveries/' . $queued->id ) )['last_error_code'] );

		self::assertSame( array( 409, 'webhook_craft_delivery_not_waiting' ), self::failure( self::call( 'POST', '/deliveries/' . $queued->id . '/cancel', $confirm ) ) );
		self::assertSame( array( 409, 'webhook_craft_delivery_in_flight' ), self::failure( self::call( 'POST', '/deliveries/' . $sending->id . '/cancel', $confirm ) ) );
		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), self::failure( self::call( 'POST', '/deliveries/999999/cancel', $confirm ) ) );
	}

	public function test_replaying_a_finished_delivery(): void {
		$flow_id = self::flow( true );
		$parent  = self::live( $flow_id, DeliveryRecord::FAILED );
		$outbox  = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new FixedClock() );

		self::assertSame( array( 400, 'webhook_craft_confirmation_required' ), self::failure( self::call( 'POST', '/deliveries/' . $parent->id . '/replay', array( 'confirm' => false ) ) ) );
		self::assertSame(
			array( 409, 'webhook_craft_idempotency_unsupported' ),
			self::failure(
				self::call(
					'POST',
					'/deliveries/' . $parent->id . '/replay',
					array(
						'confirm' => true,
						'mode'    => 'preserve',
					)
				)
			),
			'No key to preserve when the receiver takes none.'
		);

		$response = self::call( 'POST', '/deliveries/' . $parent->id . '/replay', array( 'confirm' => true ) );
		self::assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$replay = $outbox->find( (int) self::data( $response )['id'] );
		self::assertNotNull( $replay );
		self::assertSame( array( $parent->id, 'new', DeliveryRecord::QUEUED, false, $parent->event_uuid ), array( $replay->parent_id, $replay->replay_mode, $replay->status, $replay->is_test, $replay->event_uuid ) );
		self::assertNotSame( $parent->idempotency_key, $replay->idempotency_key );
		self::assertSame( $outbox->request( $parent ), $outbox->request( $replay ), 'The frozen request, encrypted again under the replay.' );

		$again = self::data( self::call( 'POST', '/deliveries/' . $parent->id . '/replay', array( 'confirm' => true ) ) );
		self::assertNotSame( $replay->id, $again['id'], 'A second confirmed replay is a new delivery.' );
		self::assertSame( 2, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $parent->id ) ) );
	}

	public function test_what_is_never_replayed(): void {
		$flow_id = self::flow( true );
		$confirm = array( 'confirm' => true );
		$replay  = static fn ( int $id ): array => self::failure( self::call( 'POST', '/deliveries/' . $id . '/replay', $confirm ) );

		self::assertSame( array( 409, 'webhook_craft_delivery_not_replayable' ), $replay( self::live( $flow_id, DeliveryRecord::QUEUED )->id ), 'Still waiting.' );
		self::assertSame( array( 409, 'webhook_craft_delivery_not_replayable' ), $replay( self::test_send( $flow_id ) ), 'A test send.' );

		$erased = self::live( $flow_id, DeliveryRecord::DELIVERED );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET request_cipher = NULL WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $erased->id ) );
		self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), $replay( $erased->id ) );

		$delivered = self::live( $flow_id, DeliveryRecord::DELIVERED );
		$services  = Plugin::rest_services( self::$test_vault );
		$flow      = $services->flows->find( $flow_id );
		self::assertNotNull( $flow );
		$services->lifecycle->disable( $flow_id, $flow->lock_version, 1 );
		self::assertSame( array( 409, 'webhook_craft_flow_disabled' ), $replay( $delivered->id ) );
		self::assertSame( 'webhook_craft_flow_disabled', self::data( self::call( 'GET', '/deliveries/' . $delivered->id ) )['replay']['blocker'] );

		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), $replay( 999999 ) );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id IS NOT NULL', self::wpdb()->prefix . Schema::DELIVERIES ) ) );
	}

	public function test_concurrent_replays_of_one_delivery_write_one_row(): void {
		$flow_id = self::flow( true );
		$parent  = self::live( $flow_id, DeliveryRecord::UNKNOWN );

		// Another administrator's replay lands between this one's sequence read and its insert.
		$connection = $this->connection();
		$connection->before[ '/^INSERT INTO \S*' . preg_quote( Schema::DELIVERIES, '/' ) . '/' ] = static function () use ( $parent ): void {
			Plugin::rest_services( self::$test_vault )->actions->replay( $parent->id, null );
		};
		self::$services = Plugin::rest_services( self::$test_vault, $connection );

		self::assertSame( array( 409, 'webhook_craft_replay_conflict' ), self::failure( self::call( 'POST', '/deliveries/' . $parent->id . '/replay', array( 'confirm' => true ) ) ) );
		self::assertSame( 1, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $parent->id ) ) );
	}

	public function test_the_flow_list_shows_the_host_and_recent_live_counts(): void {
		$flow_id = self::flow( true );
		self::test_send( $flow_id );
		self::live( $flow_id, DeliveryRecord::DELIVERED );
		self::live( $flow_id, DeliveryRecord::FAILED );
		$unpublished = Plugin::rest_services( self::$test_vault )->flows->create( 'Draft only', 1 );

		$items = array_column( self::data( self::call( 'GET', '/flows', array( 'per_page' => 100 ) ) )['items'], null, 'id' );
		$flow  = $items[ $flow_id ];
		self::assertSame( 'example.com', $flow['destination_host'] );
		self::assertSame( 7, $flow['deliveries']['recent_days'] );
		self::assertEquals(
			(object) array(
				DeliveryRecord::DELIVERED => 1,
				DeliveryRecord::FAILED    => 1,
			),
			$flow['deliveries']['counts'],
			'Test sends are not counted.'
		);
		self::assertIsString( $flow['deliveries']['last_at'] );

		self::assertNull( $items[ $unpublished->id ]['destination_host'] );
		self::assertEquals( new \stdClass(), $items[ $unpublished->id ]['deliveries']['counts'] );
		self::assertNull( $items[ $unpublished->id ]['deliveries']['last_at'] );
	}
}
