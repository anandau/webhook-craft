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
use WPVibes\WebhookCraft\Application\Execution\TestDelivery;
use WPVibes\WebhookCraft\Application\Privacy\SubjectResolverInterface;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\SubjectDeliveries;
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
	 * The replay's lock on the delivery replayed, its count of replays, and its insert.
	 */
	private const LOCK = '/^SELECT id, request_cipher IS NOT NULL AS has_request, data_subject_cipher FROM \S*webhook_craft_deliveries\S* WHERE id = \d+ FOR UPDATE/';

	private const COUNT = '/^SELECT id FROM \S*webhook_craft_deliveries\S* WHERE dedupe_hash = /';

	private const INSERT = '/^INSERT INTO \S*webhook_craft_deliveries/';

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
	 * @param int                                                         $flow_id Flow.
	 * @param string                                                      $status  State.
	 * @param (callable(array<string, mixed>): array<string, mixed>)|null $change  Changes the frozen request's members.
	 */
	private static function live( int $flow_id, string $status, ?callable $change = null ): DeliveryRecord {
		// Now, as the routes write: the flow list counts the last days only.
		$outbox = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new SystemClock() );
		$test   = $outbox->find( self::test_send( $flow_id ) );
		self::assertNotNull( $test );

		$services = Plugin::rest_services( self::$test_vault );
		$flow     = $services->flows->find( $flow_id );
		self::assertNotNull( $flow );

		$json = $outbox->request( $test );
		if ( null !== $change ) {
			$members = json_decode( $json, true );
			self::assertIsArray( $members );
			$json = (string) wp_json_encode( $change( $members ) );
		}

		list( $live ) = $outbox->enqueue( new DeliverySource( $services->flows->active_revision( $flow ), wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ), 'user:7' ), $json, null, 'safe_only', 5 );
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
			array( 'POST', '/deliveries/1/reveal', array( Capabilities::VIEW_LOGS, Capabilities::VIEW_SENSITIVE ) ),
			array( 'POST', '/test-deliveries', array( Capabilities::SEND_TESTS, Capabilities::MANAGE_FLOWS ) ),
		);
		$params = array(
			'confirm'          => true,
			'flow_id'          => 1,
			'expected_replays' => 0,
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
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::REVEALS ) ), 'A refused reveal is not audited and reveals nothing.' );
	}

	public function test_the_request_is_revealed_with_its_values_audited_and_never_cached(): void {
		$delivery = self::live( self::flow( true ), DeliveryRecord::DELIVERED );
		$user     = get_current_user_id();

		self::assertSame( array( 400, 'rest_missing_callback_param' ), self::failure( self::call( 'POST', '/deliveries/' . $delivery->id . '/reveal' ) ) );
		self::assertSame( array( 400, 'webhook_craft_confirmation_required' ), self::failure( self::call( 'POST', '/deliveries/' . $delivery->id . '/reveal', array( 'confirm' => false ) ) ) );
		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), self::failure( self::call( 'POST', '/deliveries/999999/reveal', array( 'confirm' => true ) ) ) );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::REVEALS ) ) );

		$response = self::call( 'POST', '/deliveries/' . $delivery->id . '/reveal', array( 'confirm' => true ) );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] ?? null );
		$data   = self::data( $response );
		$stored = FrozenRequest::decode( ( new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new SystemClock() ) )->request( $delivery ) );
		self::assertSame( array( $stored->method, $stored->url, $stored->body, $stored->authentication ), array( $data['method'], $data['url'], $data['body'], $data['authentication'] ) );
		self::assertSame( array( 'id', 'method', 'url', 'headers', 'content_type', 'body', 'body_bytes', 'authentication' ), array_keys( $data ), 'No credential or other value.' );

		$audit = self::wpdb()->get_results( (string) self::wpdb()->prepare( 'SELECT * FROM %i', self::wpdb()->prefix . Schema::REVEALS ), ARRAY_A );
		self::assertIsArray( $audit );
		self::assertCount( 1, $audit );
		$record = $audit[0] ?? null;
		self::assertIsArray( $record );
		self::assertSame( array( 'id', 'delivery_id', 'user_id', 'revealed_at' ), array_keys( $record ), 'Who and when, never the content.' );
		self::assertSame( array( (string) $delivery->id, (string) $user ), array( $record['delivery_id'], $record['user_id'] ) );
	}

	public function test_an_erased_request_cannot_be_revealed_or_replayed(): void {
		$delivery = self::live( self::flow( true ), DeliveryRecord::FAILED );
		self::erase( 'user:7' );

		self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), self::failure( self::call( 'POST', '/deliveries/' . $delivery->id . '/reveal', array( 'confirm' => true ) ) ) );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::REVEALS ) ), 'Nothing was revealed, so nothing is audited.' );
		self::assertSame(
			array( 409, 'webhook_craft_delivery_request_erased' ),
			self::failure(
				self::call(
					'POST',
					'/deliveries/' . $delivery->id . '/replay',
					array(
						'confirm'          => true,
						'expected_replays' => 0,
					)
				)
			)
		);
		self::assertSame( 0, self::replays_of( $delivery->id ) );
	}

	public function test_an_erasure_before_the_lock_refuses_the_replay_and_one_after_erases_it_too(): void {
		$parent = self::live( self::flow( true ), DeliveryRecord::FAILED );

		list( $response, $failure ) = $this->interleaved( $parent, 0, self::LOCK, static fn () => self::erase( 'user:7' ) );

		self::assertNull( $failure );
		self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), self::failure( $response ), 'The request read before the lock is never written.' );
		self::assertSame( 0, self::replays_of( $parent->id ) );

		// A replay made first carries the subject, so the erasure finds it too.
		$other    = self::live( self::flow( true ), DeliveryRecord::FAILED );
		$response = self::call(
			'POST',
			'/deliveries/' . $other->id . '/replay',
			array(
				'confirm'          => true,
				'expected_replays' => 0,
			)
		);
		self::assertSame( 202, $response->get_status() );
		$replay = (int) self::data( $response )['id'];
		self::assertSame( self::value( Schema::DELIVERIES, 'data_subject_ref', $other->id ), self::value( Schema::DELIVERIES, 'data_subject_ref', $replay ) );
		self::assertSame( 2, self::erase( 'user:7' ) );
		foreach ( array( $other->id, $replay ) as $id ) {
			self::assertNull( self::value( Schema::DELIVERIES, 'request_cipher', $id ) );
			self::assertNull( self::value( Schema::DELIVERIES, 'data_subject_ref', $id ) );
		}
		self::assertSame( DeliveryRecord::CANCELLED, self::value( Schema::DELIVERIES, 'status', $replay ), 'The waiting replay is cancelled.' );
	}

	public function test_a_replay_made_while_an_erasure_runs_is_erased_before_it_reports_done(): void {
		$parent     = self::live( self::flow( true ), DeliveryRecord::FAILED );
		$connection = $this->connection();
		$replay     = 0;

		// After the eraser has picked its rows and before it erases them, a replay commits.
		$connection->before['/^UPDATE \S*webhook_craft_deliveries\S* SET next_attempt_at = IF/'] = static function () use ( $parent, &$replay ): void {
			$response = self::call(
				'POST',
				'/deliveries/' . $parent->id . '/replay',
				array(
					'confirm'          => true,
					'expected_replays' => 0,
				)
			);
			self::assertSame( 202, $response->get_status() );
			$replay = (int) self::data( $response )['id'];
		};
		$eraser = new SubjectDeliveries( $connection, new SystemClock() );
		$refs   = ( self::$test_vault ?? self::vault() )->subject_refs( 'user:7' );

		self::assertSame( array( 1, false ), array_values( $eraser->erase( $refs, 100 ) ), 'The replay made meanwhile is still there.' );
		self::assertSame( array(), $connection->before, 'The replay ran.' );
		self::assertSame( array( 1, true ), array_values( $eraser->erase( $refs, 100 ) ) );

		self::assertNull( self::value( Schema::DELIVERIES, 'request_cipher', $replay ) );
		self::assertNull( self::value( Schema::DELIVERIES, 'data_subject_ref', $replay ) );
		self::assertSame( DeliveryRecord::CANCELLED, self::value( Schema::DELIVERIES, 'status', $replay ), 'It is never sent.' );
		self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), self::failure( self::call( 'POST', '/deliveries/' . $replay . '/reveal', array( 'confirm' => true ) ) ) );
	}

	public function test_a_reveal_racing_an_erasure_or_a_purge_keeps_no_audit_and_shows_nothing(): void {
		$id    = 0;
		$cases = array(
			'erasure' => static function (): void {
				self::erase( 'user:7' );
			},
			'purge'   => static function () use ( &$id ): void {
				self::wpdb()->delete( self::wpdb()->prefix . Schema::DELIVERIES, array( 'id' => $id ) );
			},
		);
		foreach ( $cases as $label => $other ) {
			$delivery   = self::live( self::flow( true ), DeliveryRecord::FAILED );
			$id         = $delivery->id;
			$connection = $this->connection();

			// After the reveal has checked the delivery and before it writes the audit record.
			$connection->before['/^INSERT INTO \S*webhook_craft_reveals/'] = $other;
			self::$services = Plugin::rest_services( self::$test_vault, $connection );

			$response       = self::call( 'POST', '/deliveries/' . $delivery->id . '/reveal', array( 'confirm' => true ) );
			self::$services = null;

			self::assertSame( array(), $connection->before, $label . ' ran.' );
			self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), self::failure( $response ), $label );
			self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE delivery_id = %d', self::wpdb()->prefix . Schema::REVEALS, $delivery->id ) ), $label . ': no audit record is left behind.' );
		}
	}

	/**
	 * Erases a subject's deliveries, on the site's connection; returns how many.
	 *
	 * @param string $identity Identity.
	 */
	private static function erase( string $identity ): int {
		return ( new SubjectDeliveries( self::wpdb(), new SystemClock() ) )->erase( ( self::$test_vault ?? self::vault() )->subject_refs( $identity ), 100 )['erased'];
	}

	public function test_a_test_send_refuses_a_revision_other_than_the_one_confirmed(): void {
		$services  = Plugin::rest_services( self::$test_vault );
		$flow_id   = self::flow( false );
		$confirmed = $services->flows->find( $flow_id );
		self::assertNotNull( $confirmed );
		self::assertNotNull( $confirmed->active_revision_id );

		// Another tab publishes after the administrator saw the confirmation.
		$published = $services->lifecycle->publish( $flow_id, PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' ), $confirmed->lock_version, 1 );
		self::assertNotSame( $confirmed->active_revision_id, $published->id );

		self::assertSame(
			array( 409, 'webhook_craft_revision_changed' ),
			self::failure(
				self::call(
					'POST',
					'/test-deliveries',
					array(
						'flow_id'     => $flow_id,
						'revision_id' => $confirmed->active_revision_id,
						'confirm'     => true,
					)
				)
			)
		);
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE flow_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $flow_id ) ), 'Nothing is queued for a revision that was not confirmed.' );

		$response = self::call(
			'POST',
			'/test-deliveries',
			array(
				'flow_id'     => $flow_id,
				'revision_id' => $published->id,
				'confirm'     => true,
			)
		);
		self::assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$outbox = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new FixedClock() );
		$test   = $outbox->find( (int) self::data( $response )['id'] );
		self::assertNotNull( $test );
		self::assertSame( $published->id, $test->revision_id );
	}

	public function test_a_test_send_of_a_real_record_whose_subject_cannot_be_read_is_refused_and_keeps_nothing(): void {
		$flow_id = self::flow( false );
		$flow    = Plugin::rest_services( self::$test_vault )->flows->find( $flow_id );
		self::assertNotNull( $flow );
		$post_id = wp_insert_post(
			array(
				'post_title'  => 'A real article',
				'post_status' => 'publish',
			),
			true
		);
		if ( ! is_int( $post_id ) ) {
			self::fail( 'The post was not created.' );
		}

		$vault   = self::$test_vault ?? self::vault();
		$clock   = new SystemClock();
		$set     = TriggerSet::for_site( $clock );
		$catalog = BuiltinCatalog::create( $set );
		$failing = new class() implements SubjectResolverInterface {
			public function subject( EntityReference $entity ): ?string {
				throw new \RuntimeException( 'unreadable' );
			}
		};
		$tests   = new TestDelivery(
			static fn ( SampleReference $sample ): EngineCatalog => $sample->is_synthetic() ? BuiltinCatalog::create( $set ) : $catalog,
			$set->triggers,
			new FlowRepository( self::wpdb(), $vault, $clock ),
			new CredentialRepository( self::wpdb(), $vault, $clock ),
			new DeliveryRepository( self::wpdb(), $vault, $clock ),
			$clock,
			'en_US',
			wp_timezone(),
			null,
			$failing
		);

		self::assertSame( 'webhook_craft_subject_unresolved', self::code_of( static fn () => $tests->queue( $flow, SampleReference::record( new EntityReference( 'post', $post_id ) ) ) ) );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE flow_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $flow_id ) ), 'Nothing is queued or kept.' );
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

		$send = static fn ( array $params ): WP_REST_Response => self::call( 'POST', '/deliveries/' . $parent->id . '/replay', $params );

		self::assertSame( array( 400, 'rest_missing_callback_param' ), self::failure( $send( array( 'confirm' => true ) ) ), 'The replay count seen is required.' );
		self::assertSame(
			array( 400, 'webhook_craft_confirmation_required' ),
			self::failure(
				$send(
					array(
						'confirm'          => false,
						'expected_replays' => 0,
					)
				)
			)
		);
		self::assertSame(
			array( 409, 'webhook_craft_idempotency_unsupported' ),
			self::failure(
				$send(
					array(
						'confirm'          => true,
						'expected_replays' => 0,
						'mode'             => 'preserve',
					)
				)
			),
			'No key to preserve when the receiver takes none.'
		);
		self::assertSame( 0, self::data( self::call( 'GET', '/deliveries/' . $parent->id ) )['replay']['count'] );

		$response = $send(
			array(
				'confirm'          => true,
				'expected_replays' => 0,
			)
		);
		self::assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$replay = $outbox->find( (int) self::data( $response )['id'] );
		self::assertNotNull( $replay );
		self::assertSame( array( $parent->id, 'new', DeliveryRecord::QUEUED, false, $parent->event_uuid ), array( $replay->parent_id, $replay->replay_mode, $replay->status, $replay->is_test, $replay->event_uuid ) );
		self::assertNotSame( $parent->idempotency_key, $replay->idempotency_key );
		self::assertSame( $outbox->request( $parent ), $outbox->request( $replay ), 'The frozen request, encrypted again under the replay.' );

		self::assertSame( 1, self::data( self::call( 'GET', '/deliveries/' . $parent->id ) )['replay']['count'] );

		$stale = array(
			'confirm'          => true,
			'expected_replays' => 0,
		);
		self::assertSame( array( 409, 'webhook_craft_replay_conflict' ), self::failure( $send( $stale ) ), 'A second click on the same view is refused.' );
		$ahead = array(
			'confirm'          => true,
			'expected_replays' => 2,
		);
		self::assertSame( array( 409, 'webhook_craft_replay_conflict' ), self::failure( $send( $ahead ) ), 'A count never shown is refused.' );

		$again = self::data(
			$send(
				array(
					'confirm'          => true,
					'expected_replays' => 1,
				)
			)
		);
		self::assertNotSame( $replay->id, $again['id'], 'A second confirmed replay is a new delivery.' );
		self::assertSame( 2, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $parent->id ) ) );
	}

	public function test_what_is_never_replayed(): void {
		$flow_id = self::flow( true );
		$confirm = array(
			'confirm'          => true,
			'expected_replays' => 0,
		);
		$replay  = static fn ( int $id ): array => self::failure( self::call( 'POST', '/deliveries/' . $id . '/replay', $confirm ) );

		self::assertSame( array( 409, 'webhook_craft_delivery_not_replayable' ), $replay( self::live( $flow_id, DeliveryRecord::QUEUED )->id ), 'Still waiting.' );
		self::assertSame( array( 409, 'webhook_craft_delivery_not_replayable' ), $replay( self::test_send( $flow_id ) ), 'A test send.' );

		$erased = self::live( $flow_id, DeliveryRecord::DELIVERED );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET request_cipher = NULL WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $erased->id ) );
		self::assertSame( array( 409, 'webhook_craft_delivery_request_erased' ), $replay( $erased->id ) );

		// A credential revoked since it was sent.
		$services   = Plugin::rest_services( self::$test_vault );
		$revoked    = self::live( $flow_id, DeliveryRecord::FAILED );
		$credential = $services->credentials->create( 'Revoked', CredentialType::BEARER, array(), array( 'token' => 'synthetic' ), 1 );
		$services->credentials->revoke( $credential->id );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'credential_id' => $credential->id ), array( 'id' => $revoked->id ) );
		self::assertSame( array( 409, 'webhook_craft_credential_unavailable' ), $replay( $revoked->id ) );
		self::assertSame( 'webhook_craft_credential_unavailable', self::data( self::call( 'GET', '/deliveries/' . $revoked->id ) )['replay']['blocker'] );

		// A destination the endpoint policy refuses now.
		$refused = self::live(
			$flow_id,
			DeliveryRecord::FAILED,
			static function ( array $members ): array {
				$members['url'] = 'http://example.com/hook';

				return $members;
			}
		);
		self::assertSame( array( 409, 'webhook_craft_destination_not_allowed' ), $replay( $refused->id ) );

		$delivered = self::live( $flow_id, DeliveryRecord::DELIVERED );
		$flow      = $services->flows->find( $flow_id );
		self::assertNotNull( $flow );
		$services->lifecycle->disable( $flow_id, $flow->lock_version, 1 );
		self::assertSame( array( 409, 'webhook_craft_flow_disabled' ), $replay( $delivered->id ) );
		self::assertSame( 'webhook_craft_flow_disabled', self::data( self::call( 'GET', '/deliveries/' . $delivered->id ) )['replay']['blocker'] );

		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), $replay( 999999 ) );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id IS NOT NULL', self::wpdb()->prefix . Schema::DELIVERIES ) ) );
	}

	public function test_a_replay_preserving_the_key_reuses_it(): void {
		$flow_id = self::flow( true );
		$parent  = self::live(
			$flow_id,
			DeliveryRecord::UNKNOWN,
			static function ( array $members ): array {
				$members['idempotency_header'] = 'Idempotency-Key';

				return $members;
			}
		);
		self::assertSame( 'preserve', self::data( self::call( 'GET', '/deliveries/' . $parent->id ) )['replay']['default_mode'] );

		$response = self::call(
			'POST',
			'/deliveries/' . $parent->id . '/replay',
			array(
				'confirm'          => true,
				'expected_replays' => 0,
			)
		);
		self::assertSame( 202, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$replay = Plugin::rest_services( self::$test_vault )->deliveries->find( (int) self::data( $response )['id'] );
		self::assertNotNull( $replay );
		self::assertSame( array( 'preserve', $parent->id ), array( $replay->replay_mode, $replay->parent_id ) );
		self::assertSame( $parent->idempotency_key, $replay->idempotency_key, 'The receiver sees the same key and can drop a duplicate.' );
	}

	/**
	 * Replays a delivery through the route from a view that saw `$expected` replays, with
	 * `$other` run on the site's own connection just before this replay's first query that
	 * matches `$pattern`. While this replay holds its lock the other step can only wait: it
	 * waits one second, then fails, and its failure code is returned.
	 *
	 * @param DeliveryRecord $replayed Delivery replayed.
	 * @param int            $expected Replays the view saw.
	 * @param string         $pattern  Query before which the other step runs.
	 * @param callable       $other    The other step.
	 * @return array{WP_REST_Response, string|null} This replay's answer, and the other step's failure.
	 */
	private function interleaved( DeliveryRecord $replayed, int $expected, string $pattern, callable $other ): array {
		$failure    = null;
		$connection = $this->connection();

		$connection->before[ $pattern ] = static function () use ( $other, &$failure ): void {
			$wait     = (int) self::wpdb()->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
			$suppress = self::wpdb()->suppress_errors( true );
			self::wpdb()->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
			try {
				$other();
			} catch ( \Throwable $e ) {
				$failure = $e->getMessage();
			} finally {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', max( 1, $wait ) ) );
				self::wpdb()->suppress_errors( $suppress );
			}
		};
		self::$services                 = Plugin::rest_services( self::$test_vault, $connection );

		$response = self::call(
			'POST',
			'/deliveries/' . $replayed->id . '/replay',
			array(
				'confirm'          => true,
				'expected_replays' => $expected,
			)
		);
		self::assertSame( array(), $connection->before, 'The other step ran.' );

		return array( $response, $failure );
	}

	/**
	 * Replays of a delivery.
	 *
	 * @param int $parent_id Delivery.
	 */
	private static function replays_of( int $parent_id ): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_delivery_id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $parent_id ) );
	}

	/**
	 * A delivery that finished a number of days ago, with a replay that finished too.
	 *
	 * @param int $days Days since both finished.
	 * @return array{DeliveryRecord, DeliveryRecord} The delivery and its replay.
	 */
	private function old_family( int $days ): array {
		$parent         = self::live( self::flow( true ), DeliveryRecord::FAILED );
		$outbox         = new DeliveryRepository( self::wpdb(), self::$test_vault ?? self::vault(), new SystemClock() );
		list( $replay ) = $outbox->replay( $parent, $outbox->request( $parent ), DeliveryRepository::REPLAY_NEW, 1 );

		$then = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		foreach ( array( $parent->id, $replay->id ) as $id ) {
			self::wpdb()->update(
				self::wpdb()->prefix . Schema::DELIVERIES,
				array(
					'status'      => DeliveryRecord::FAILED,
					'created_at'  => $then,
					'terminal_at' => $then,
				),
				array( 'id' => $id )
			);
		}

		return array( $parent, $replay );
	}

	/**
	 * The retention purge, on the site's connection, at the real time.
	 */
	private static function purge(): int {
		return ( new DeliveryRetention( self::wpdb(), new SystemClock() ) )->purge( 30, 200 )['purged'];
	}

	public function test_a_replay_written_before_the_lock_is_taken_wins(): void {
		$parent = self::live( self::flow( true ), DeliveryRecord::UNKNOWN );

		list( $response, $failure ) = $this->interleaved( $parent, 0, self::LOCK, static fn () => Plugin::rest_services( self::$test_vault )->actions->replay( $parent->id, null, 0 ) );

		self::assertNull( $failure );
		self::assertSame( array( 409, 'webhook_craft_replay_conflict' ), self::failure( $response ), 'The same view cannot replay twice (D41).' );
		self::assertSame( 1, self::replays_of( $parent->id ) );
	}

	public function test_a_second_replay_waits_while_the_first_holds_the_lock(): void {
		foreach ( array( self::COUNT, self::INSERT ) as $pattern ) {
			$parent = self::live( self::flow( true ), DeliveryRecord::UNKNOWN );

			list( $response, $failure ) = $this->interleaved( $parent, 0, $pattern, static fn () => Plugin::rest_services( self::$test_vault )->actions->replay( $parent->id, null, 0 ) );

			self::assertSame( 'webhook_craft_database_error', $failure, $pattern . ': the other replay could only wait for the lock.' );
			self::assertSame( 202, $response->get_status(), $pattern );
			self::assertSame( 1, self::replays_of( $parent->id ), $pattern . ': exactly one replay is written.' );
		}
	}

	public function test_a_stale_confirmation_after_its_family_is_purged_writes_nothing(): void {
		list( $parent, $first ) = $this->old_family( 40 );

		// The view showed no replays; replay #1 was made and then the whole family purged.
		list( $response, $failure ) = $this->interleaved( $parent, 0, self::LOCK, static fn () => self::assertSame( 2, self::purge() ) );

		self::assertNull( $failure );
		self::assertSame( array( 404, 'webhook_craft_delivery_not_found' ), self::failure( $response ) );
		self::assertNull( self::value( Schema::DELIVERIES, 'id', $first->id ) );
		self::assertSame( '0', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE event_uuid = %s', self::wpdb()->prefix . Schema::DELIVERIES, $parent->event_uuid ) ), 'No orphan replay is written.' );
	}

	public function test_a_purge_waits_for_a_replay_holding_the_lock(): void {
		list( $parent, $first ) = $this->old_family( 40 );

		list( $response, $failure ) = $this->interleaved( $parent, 1, self::COUNT, static fn () => self::purge() );

		self::assertSame( 'webhook_craft_database_error', $failure, 'The purge could only wait for the lock.' );
		self::assertSame( 202, $response->get_status() );
		self::assertSame( 2, self::replays_of( $parent->id ) );
		self::assertSame( 0, self::purge(), 'A family with a new replay is kept.' );
		self::assertNotNull( self::value( Schema::DELIVERIES, 'id', $first->id ) );
	}

	public function test_a_replay_whose_connection_is_replaced_writes_nothing(): void {
		foreach ( array( self::LOCK, self::COUNT, self::INSERT ) as $pattern ) {
			$parent = self::live( self::flow( true ), DeliveryRecord::FAILED );

			// wpdb reconnects and repeats the statement on a new session, without the lock.
			$connection                     = $this->connection();
			$connection->before[ $pattern ] = array( $connection, 'reconnect' );
			self::$services                 = Plugin::rest_services( self::$test_vault, $connection );

			$response = self::call(
				'POST',
				'/deliveries/' . $parent->id . '/replay',
				array(
					'confirm'          => true,
					'expected_replays' => 0,
				)
			);

			self::assertSame( array(), $connection->before, $pattern . ': the connection was replaced.' );
			self::assertSame( 'webhook_craft_database_error', self::failure( $response )[1], $pattern );
			self::assertSame( 0, self::replays_of( $parent->id ), $pattern . ': nothing is written.' );
		}
	}

	public function test_a_purge_after_a_lost_connection_leaves_no_replay(): void {
		list( $parent, $first ) = $this->old_family( 40 );

		// The view saw one replay. Its connection is replaced just before the insert, which
		// releases the lock, and the purge removes the whole family in that moment.
		$connection = $this->connection();
		$purged     = null;

		$connection->before[ self::INSERT ] = static function () use ( $connection, &$purged ): void {
			$connection->reconnect();
			$purged = self::purge();
		};
		self::$services                     = Plugin::rest_services( self::$test_vault, $connection );

		$response = self::call(
			'POST',
			'/deliveries/' . $parent->id . '/replay',
			array(
				'confirm'          => true,
				'expected_replays' => 1,
			)
		);

		self::assertSame( 2, $purged, 'The purge ran while the replay had lost its lock.' );
		self::assertSame( 'webhook_craft_database_error', self::failure( $response )[1] );
		self::assertNull( self::value( Schema::DELIVERIES, 'id', $first->id ) );
		self::assertSame( '0', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE event_uuid = %s', self::wpdb()->prefix . Schema::DELIVERIES, $parent->event_uuid ) ), 'No orphan replay is written or queued.' );
	}

	public function test_a_committed_send_is_not_reported_as_failed(): void {
		$flow_id = self::flow( true );
		$parent  = self::live( $flow_id, DeliveryRecord::FAILED );

		// Any read of a delivery by its hash fails from here on: a fresh insert needs none.
		$connection         = $this->connection();
		$connection->fail[] = '/^SELECT id, uuid, .* WHERE dedupe_hash = /s';
		self::$services     = Plugin::rest_services( self::$test_vault, $connection );

		$replay = self::call(
			'POST',
			'/deliveries/' . $parent->id . '/replay',
			array(
				'confirm'          => true,
				'expected_replays' => 0,
			)
		);
		self::assertSame( 202, $replay->get_status(), (string) wp_json_encode( $replay->get_data() ) );
		$test = self::call(
			'POST',
			'/test-deliveries',
			array(
				'flow_id' => $flow_id,
				'confirm' => true,
			)
		);
		self::assertSame( 202, $test->get_status(), (string) wp_json_encode( $test->get_data() ) );

		// The answers describe the rows written.
		$outbox = Plugin::rest_services( self::$test_vault )->deliveries;
		foreach ( array( $replay, $test ) as $response ) {
			$data    = self::data( $response );
			$written = $outbox->find( (int) $data['id'] );
			self::assertNotNull( $written );
			self::assertSame( array( $written->uuid, DeliveryRecord::QUEUED ), array( $data['uuid'], $data['status'] ) );
		}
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

		// The detail names the published revision's host too, for the test send's confirmation.
		self::assertSame( 'example.com', self::data( self::call( 'GET', '/flows/' . $flow_id ) )['destination_host'] );
		self::assertNull( self::data( self::call( 'GET', '/flows/' . $unpublished->id ) )['destination_host'] );
		self::assertNull( $items[ $unpublished->id ]['deliveries']['last_at'] );
	}

	public function test_flow_activity_reads_only_the_asked_flows(): void {
		$first  = self::flow( true );
		$middle = self::flow( true );
		$last   = self::flow( true );
		self::live( $first, DeliveryRecord::DELIVERED );
		self::live( $middle, DeliveryRecord::FAILED );
		self::live( $last, DeliveryRecord::FAILED );

		// Both queries name the asked flows and no range around them.
		$ids        = '\\(' . $first . ', ' . $last . '\\)';
		$connection = $this->connection();
		$connection->before[ '/COUNT\\(\\*\\) AS n FROM \\S+ WHERE flow_id IN ' . $ids . ' AND /' ] = static function (): void {};
		$connection->before[ '/ WHERE f\\.id IN ' . $ids . '$/' ]                                   = static function (): void {};
		$connection->fail[] = '/BETWEEN/';

		$activity = Plugin::rest_services( self::$test_vault, $connection )->history->activity( array( $first, $last ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		self::assertSame( array(), $connection->before );
		self::assertSame( array( $first, $last ), array_keys( $activity ) );
		self::assertSame( array( DeliveryRecord::DELIVERED => 1 ), $activity[ $first ]['counts'] );
		self::assertSame( array( DeliveryRecord::FAILED => 1 ), $activity[ $last ]['counts'] );
		self::assertSame( DeliveryRecord::FAILED, $activity[ $last ]['last']['status'] ?? null );
	}

	public function test_the_flow_list_names_each_last_live_delivery_and_which_flows_are_failing(): void {
		$healthy = self::flow( true );
		self::live( $healthy, DeliveryRecord::FAILED );
		self::live( $healthy, DeliveryRecord::DELIVERED );

		$failing = self::flow( true );
		self::live( $failing, DeliveryRecord::DELIVERED );
		$last = self::live( $failing, DeliveryRecord::FAILED );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'last_http_status' => 503 ), array( 'id' => $last->id ) );
		self::test_send( $failing );

		// Disabled flows and deliveries still being retried are not failing.
		$disabled = self::flow( false );
		self::live( $disabled, DeliveryRecord::FAILED );
		$retrying = self::flow( true );
		self::live( $retrying, DeliveryRecord::RETRY_WAIT );
		$quiet = self::flow( true );

		$page  = self::data( self::call( 'GET', '/flows', array( 'per_page' => 100 ) ) );
		$items = array_column( $page['items'], null, 'id' );

		self::assertSame( array( DeliveryRecord::FAILED, 503 ), array( $items[ $failing ]['deliveries']['last']['status'], $items[ $failing ]['deliveries']['last']['http_status'] ), 'A newer test send is not the last live delivery.' );
		self::assertIsString( $items[ $failing ]['deliveries']['last']['at'] );
		self::assertSame( array( DeliveryRecord::DELIVERED, null ), array( $items[ $healthy ]['deliveries']['last']['status'], $items[ $healthy ]['deliveries']['last']['http_status'] ) );
		self::assertNull( $items[ $quiet ]['deliveries']['last'] );

		self::assertSame( array( $failing ), array_column( self::data( self::call( 'GET', '/flows', array( 'view' => 'failing' ) ) )['items'], 'id' ) );
		self::assertSame(
			array(
				'all'         => 5,
				'enabled'     => 4,
				'disabled'    => 1,
				'failing'     => 1,
				'unpublished' => 0,
			),
			$page['views']
		);
		self::assertSame( DeliveryRecord::RETRY_WAIT, $items[ $retrying ]['deliveries']['last']['status'] );
	}
}
