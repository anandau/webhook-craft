<?php
/**
 * Integration tests for the credentials, settings and health routes.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Cli\Command;
use WPVibes\WebhookCraft\Cli\Operations;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\GlobalPause;
use WPVibes\WebhookCraft\Infrastructure\System\ResumeHold;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Rest\RestServices;
use WPVibes\WebhookCraft\Rest\Routes;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;
use WPVibes\WebhookCraft\Tests\Support\RecordingOutput;
use WPVibes\WebhookCraft\Tests\Support\RecordingScheduler;
use WPVibes\WebhookCraft\Tests\Support\SwitchGate;

/**
 * `webhook-craft/v1` credentials, settings and health (ARCHITECTURE.md §12–§15; ADR-0020).
 * The routes run under a test namespace with a vault over a synthetic key. No test sends a
 * request: WordPress HTTP is short-circuited and must stay unused.
 */
final class RestOperationsTest extends IntegrationTestCase {

	private const TEST_NAMESPACE = 'webhook-craft-ops-test/v1';

	private const TOKEN = 'tok_synthetic_0123456789abcdef';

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

	/**
	 * The origin recorded before the test, restored after it.
	 *
	 * @var mixed
	 */
	private mixed $origin = false;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::$test_vault ??= self::vault();
		$vault              = self::$test_vault;

		if ( ! isset( rest_get_server()->get_routes()[ '/' . self::TEST_NAMESPACE . '/settings' ] ) ) {
			( new Routes( static fn () => self::$services ?? Plugin::rest_services( $vault ), self::TEST_NAMESPACE ) )->routes();
		}

		$this->origin = get_option( SiteOrigin::OPTION );
		delete_option( GlobalPause::OPTION );
		delete_option( ResumeHold::OPTION );
		add_filter( 'pre_http_request', array( $this, 'no_http' ) );

		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		self::$services = null;
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		delete_option( GlobalPause::OPTION );
		delete_option( ResumeHold::OPTION );
		if ( false === $this->origin ) {
			delete_option( SiteOrigin::OPTION );
		} else {
			update_option( SiteOrigin::OPTION, $this->origin, true );
		}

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
	 * @param array<string, mixed> $params Parameters: query for GET and DELETE, JSON body otherwise.
	 * @param string               $prefix Namespace.
	 */
	private static function call( string $method, string $route, array $params = array(), string $prefix = self::TEST_NAMESPACE ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . $prefix . $route );
		if ( 'GET' === $method || 'DELETE' === $method ) {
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
	 * The response's error code.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private static function code( WP_REST_Response $response ): string {
		$data = self::data( $response );

		return is_string( $data['code'] ?? null ) ? $data['code'] : '';
	}

	/**
	 * Creates a bearer credential.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>
	 */
	private static function bearer( string $name = 'Automation token' ): array {
		$response = self::call(
			'POST',
			'/credentials',
			array(
				'name'   => $name,
				'type'   => 'bearer',
				'secret' => array( 'token' => self::TOKEN ),
			)
		);
		self::assertSame( 201, $response->get_status(), self::code( $response ) );

		return self::data( $response );
	}

	/**
	 * Queues deliveries of a published revision, optionally bound to a credential.
	 *
	 * @param int             $count         Deliveries.
	 * @param int|null        $credential_id Credential ID.
	 * @param FixedClock|null $clock         When they are queued; the fixed test date by
	 *                                       default. A test that claims them with the real
	 *                                       clock queues them now, or the seven-day expiry
	 *                                       (D67) would cancel them at the claim.
	 */
	private static function queue( int $count, ?int $credential_id = null, ?FixedClock $clock = null ): void {
		$clock  ??= new FixedClock();
		$vault    = self::$test_vault ?? self::vault();
		$flows    = new FlowRepository( self::wpdb(), $vault, $clock );
		$flow     = $flows->create( 'Queued ' . wp_generate_password( 6, false ), 1 );
		$revision = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 0, 1 );
		$outbox   = new DeliveryRepository( self::wpdb(), $vault, $clock );

		for ( $i = 0; $i < $count; $i++ ) {
			$outbox->enqueue( new DeliverySource( $revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ) ), '{"request":1}', $credential_id, 'safe_only', 5 );
		}
	}

	/**
	 * A fixed clock at the real current time, for tests whose code under test reads the real
	 * clock.
	 */
	private static function now(): FixedClock {
		return new FixedClock( gmdate( 'Y-m-d\\TH:i:s\\Z' ) );
	}

	/**
	 * How many deliveries have a status.
	 *
	 * @param string $status Status.
	 */
	private static function count_status( string $status ): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::wpdb()->prefix . Schema::DELIVERIES, $status ) );
	}

	public function test_each_route_needs_its_capability(): void {
		$routes = array(
			array( 'GET', '/credentials', array(), Capabilities::MANAGE_CREDENTIALS ),
			array(
				'POST',
				'/credentials',
				array(
					'name'   => 'X',
					'type'   => 'bearer',
					'secret' => array( 'token' => self::TOKEN ),
				),
				Capabilities::MANAGE_CREDENTIALS,
			),
			array( 'PATCH', '/credentials/1', array( 'secret' => array( 'token' => self::TOKEN ) ), Capabilities::MANAGE_CREDENTIALS ),
			array( 'DELETE', '/credentials/1', array(), Capabilities::MANAGE_CREDENTIALS ),
			array( 'GET', '/settings', array(), Capabilities::MANAGE_SETTINGS ),
			array( 'PATCH', '/settings', array( 'paused' => true ), Capabilities::MANAGE_SETTINGS ),
			array( 'GET', '/health', array(), Capabilities::MANAGE_SETTINGS ),
			array( 'GET', '/diagnostics', array(), Capabilities::MANAGE_SETTINGS ),
		);

		// A flow manager has every capability but the one each route needs.
		$manager = new \WP_User( self::user( 'editor' ) );
		foreach ( Capabilities::all() as $capability ) {
			$manager->add_cap( $capability );
		}

		foreach ( array( Routes::NAMESPACE, self::TEST_NAMESPACE ) as $prefix ) {
			foreach ( $routes as list( $method, $route, $params, $capability ) ) {
				wp_set_current_user( 0 );
				self::assertSame( 401, self::call( $method, $route, $params, $prefix )->get_status(), "Logged out: $method $route" );

				$manager->remove_cap( $capability );
				wp_set_current_user( $manager->ID );
				self::assertSame( 403, self::call( $method, $route, $params, $prefix )->get_status(), "Without $capability: $method $route" );
				$manager->add_cap( $capability );
			}
		}

		self::assertFalse( GlobalPause::is_paused(), 'Nothing was changed.' );
		self::assertSame( 0, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::CREDENTIALS ) ) );
	}

	public function test_a_secret_is_write_only(): void {
		$created = self::bearer();
		$listed  = self::data( self::call( 'GET', '/credentials' ) );

		self::assertSame( array( 'Automation token', 'bearer', true, null ), array( $created['name'], $created['type'], $created['active'], $created['header'] ) );
		self::assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( array( $created, $listed ) ) );
		self::assertSame( array( $created['uuid'] ), array_column( $listed['items'], 'uuid' ) );
		self::assertStringNotContainsString( self::TOKEN, (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT secret_cipher FROM %i', self::wpdb()->prefix . Schema::CREDENTIALS ) ), 'Stored encrypted.' );

		$invalid = self::call(
			'POST',
			'/credentials',
			array(
				'name'   => 'Bad',
				'type'   => 'bearer',
				'secret' => array( 'token' => "has\nnewline-" . self::TOKEN ),
			)
		);
		self::assertSame( array( 400, 'webhook_craft_credential_secret_invalid' ), array( $invalid->get_status(), self::code( $invalid ) ) );
		self::assertStringNotContainsString( self::TOKEN, (string) wp_json_encode( $invalid->get_data() ), 'An error never echoes the secret.' );
	}

	public function test_basic_and_header_credentials(): void {
		// Members may come in any order.
		$basic = self::call(
			'POST',
			'/credentials',
			array(
				'name'   => 'Basic',
				'type'   => 'basic',
				'secret' => array(
					'password' => 'pa:ss word',
					'username' => 'robot',
				),
			)
		);
		self::assertSame( 201, $basic->get_status(), self::code( $basic ) );

		$header = self::data(
			self::call(
				'POST',
				'/credentials',
				array(
					'name'          => 'Header key',
					'type'          => 'api_key_header',
					'public_config' => array( 'header' => 'X-Api-Key' ),
					'secret'        => array( 'value' => self::TOKEN ),
				)
			)
		);
		self::assertSame( 'X-Api-Key', $header['header'] );

		$reserved = self::call(
			'POST',
			'/credentials',
			array(
				'name'          => 'Reserved',
				'type'          => 'api_key_header',
				'public_config' => array( 'header' => 'Authorization' ),
				'secret'        => array( 'value' => self::TOKEN ),
			)
		);
		self::assertSame( 400, $reserved->get_status() );
	}

	public function test_rotating_and_revoking(): void {
		$created = self::bearer();
		$rotated = self::call( 'PATCH', '/credentials/' . $created['id'], array( 'secret' => array( 'token' => self::TOKEN . '-new' ) ) );
		self::assertSame( 200, $rotated->get_status(), self::code( $rotated ) );
		self::assertTrue( self::data( $rotated )['active'] );

		self::queue( 3, (int) $created['id'] );
		self::queue( 2 );

		$revoked = self::data( self::call( 'DELETE', '/credentials/' . $created['id'] ) );
		self::assertSame( array( false, 3 ), array( $revoked['active'], $revoked['blocked_deliveries'] ) );
		self::assertSame( array( 3, 2 ), array( self::count_status( DeliveryRecord::BLOCKED ), self::count_status( DeliveryRecord::QUEUED ) ), 'Only its waiting deliveries are blocked.' );

		$again = self::call( 'PATCH', '/credentials/' . $created['id'], array( 'secret' => array( 'token' => self::TOKEN ) ) );
		self::assertSame( array( 409, 'webhook_craft_credential_revoked' ), array( $again->get_status(), self::code( $again ) ) );
		self::assertSame( 404, self::call( 'DELETE', '/credentials/999999' )->get_status() );

		self::assertSame( array(), self::data( self::call( 'GET', '/credentials' ) )['items'], 'Revoked credentials are not listed by default.' );
		self::assertSame( 1, self::data( self::call( 'GET', '/credentials', array( 'status' => 'revoked' ) ) )['total'] );
	}

	public function test_the_list_counts_enabled_flows_using_each_credential(): void {
		$used   = self::bearer( 'Used' );
		$unused = self::bearer( 'Unused' );

		$definition = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' ), false );
		self::assertInstanceOf( \stdClass::class, $definition );
		$definition->destination->authentication = (object) array(
			'type'       => 'bearer',
			'credential' => $used['uuid'],
		);

		$services = Plugin::rest_services( self::$test_vault );
		foreach ( array( 'One', 'Two' ) as $name ) {
			$flow  = $services->flows->create( $name, 1 );
			$saved = $services->lifecycle->save_draft( $flow->id, (string) wp_json_encode( $definition ), 0, 1 );
			$services->lifecycle->publish( $flow->id, (string) wp_json_encode( $definition ), $saved->lock_version, 1 );
			if ( 'One' === $name ) {
				$services->lifecycle->enable( $flow->id, $saved->lock_version + 1, 1 );
			}
		}

		$items = array_column( self::data( self::call( 'GET', '/credentials' ) )['items'], 'references', 'uuid' );
		self::assertSame( array( 1, 0 ), array( $items[ $used['uuid'] ], $items[ $unused['uuid'] ] ), 'Only enabled flows count.' );
	}

	public function test_pausing_holds_and_lifting_it_is_a_review(): void {
		self::queue( 2 );

		$paused = self::data( self::call( 'PATCH', '/settings', array( 'paused' => true ) ) );
		self::assertSame( array( true, 'webhook_craft_paused', 2 ), array( $paused['paused'], $paused['send_gate'], $paused['waiting'] ) );
		self::assertSame( 2, self::count_status( DeliveryRecord::QUEUED ), 'Pausing cancels nothing.' );

		$unchosen = self::call( 'PATCH', '/settings', array( 'paused' => false ) );
		self::assertSame( array( 409, 'webhook_craft_waiting_choice_required' ), array( $unchosen->get_status(), self::code( $unchosen ) ) );
		self::assertTrue( GlobalPause::is_paused(), 'Still paused.' );

		$cancelled = self::data(
			self::call(
				'PATCH',
				'/settings',
				array(
					'paused'  => false,
					'waiting' => 'cancel',
				)
			)
		);
		self::assertSame( array( false, 0 ), array( $cancelled['paused'], $cancelled['waiting'] ) );
		self::assertSame( 2, self::count_status( DeliveryRecord::CANCELLED ) );

		self::queue( 1 );
		self::call( 'PATCH', '/settings', array( 'paused' => true ) );
		$sent = self::data(
			self::call(
				'PATCH',
				'/settings',
				array(
					'paused'  => false,
					'waiting' => 'send',
				)
			)
		);
		self::assertSame( array( false, 1 ), array( $sent['paused'], $sent['waiting'] ), 'Sending keeps them queued for the worker.' );

		self::assertSame( 400, self::call( 'PATCH', '/settings', array( 'waiting' => 'later' ) )->get_status() );
	}

	public function test_the_data_settings_are_checked_before_anything_changes(): void {
		delete_option( DataSettings::RETENTION_OPTION );
		delete_option( DataSettings::UNINSTALL_OPTION );
		try {
			$state = self::data( self::call( 'GET', '/settings' ) );
			self::assertSame( array( 30, false ), array( $state['retention_days'], $state['delete_data_on_uninstall'] ) );

			foreach ( array( 0, 91, '30 days' ) as $invalid ) {
				$response = self::call(
					'PATCH',
					'/settings',
					array(
						'paused'                   => true,
						'retention_days'           => $invalid,
						'delete_data_on_uninstall' => true,
					)
				);
				self::assertSame( array( 400, 'rest_invalid_param' ), array( $response->get_status(), self::code( $response ) ) );
			}
			self::assertFalse( GlobalPause::is_paused(), 'An invalid retention changes nothing else.' );
			self::assertSame( array( 30, false ), array( DataSettings::retention_days(), DataSettings::deletes_on_uninstall() ) );

			$saved = self::data(
				self::call(
					'PATCH',
					'/settings',
					array(
						'retention_days'           => 7,
						'delete_data_on_uninstall' => true,
					)
				)
			);
			self::assertSame( array( 7, true, false ), array( $saved['retention_days'], $saved['delete_data_on_uninstall'], $saved['paused'] ) );

			$kept = self::data( self::call( 'PATCH', '/settings', array( 'paused' => true ) ) );
			self::assertSame( array( 7, true ), array( $kept['retention_days'], $kept['delete_data_on_uninstall'] ), 'A field left out is kept.' );
		} finally {
			delete_option( DataSettings::RETENTION_OPTION );
			delete_option( DataSettings::UNINSTALL_OPTION );
		}
	}

	public function test_the_agent_switches_are_off_by_default_and_saved_alone(): void {
		delete_option( AgentSettings::OPTION );
		try {
			$state = self::data( self::call( 'GET', '/settings' ) );
			self::assertSame(
				array(
					'available' => AgentSettings::api_available(),
					'discovery' => false,
					'read'      => false,
					'drafts'    => false,
					'logs'      => false,
					'mcp'       => false,
				),
				$state['agent_access']
			);

			// A switch that does not exist, such as one to send, and a value that is not true or false.
			foreach ( array( array( 'send' => true ), array( 'publish' => true ), array( 'discovery' => 'yes' ) ) as $invalid ) {
				$response = self::call(
					'PATCH',
					'/settings',
					array(
						'paused'       => true,
						'agent_access' => $invalid,
					)
				);
				self::assertSame( array( 400, 'rest_invalid_param' ), array( $response->get_status(), self::code( $response ) ) );
			}
			self::assertFalse( GlobalPause::is_paused(), 'An invalid switch changes nothing else.' );
			self::assertFalse( AgentSettings::enabled( AgentSettings::DISCOVERY ) );

			$saved = self::data( self::call( 'PATCH', '/settings', array( 'agent_access' => array( 'discovery' => true ) ) ) );
			self::assertTrue( $saved['agent_access']['discovery'] );
			self::assertSame( 30, $saved['retention_days'], 'Other settings are kept.' );

			$kept = self::data( self::call( 'PATCH', '/settings', array( 'retention_days' => 30 ) ) );
			self::assertTrue( $kept['agent_access']['discovery'], 'A switch left out is kept.' );

			$drafts = self::data( self::call( 'PATCH', '/settings', array( 'agent_access' => array( 'drafts' => true ) ) ) );
			self::assertSame(
				array( true, false, true, false ),
				array( $drafts['agent_access']['discovery'], $drafts['agent_access']['read'], $drafts['agent_access']['drafts'], $drafts['agent_access']['logs'] ),
				'Each switch is independent: drafts turn on neither reading flows nor logs.'
			);

			wp_set_current_user( self::user( 'editor' ) );
			self::assertContains( self::call( 'PATCH', '/settings', array( 'agent_access' => array( 'discovery' => false ) ) )->get_status(), array( 401, 403 ) );
			self::assertTrue( AgentSettings::enabled( AgentSettings::DISCOVERY ), 'Only a settings manager changes it.' );
		} finally {
			delete_option( AgentSettings::OPTION );
		}
	}

	public function test_the_resume_hold_and_the_origin_are_released_by_review(): void {
		update_option( ResumeHold::OPTION, ResumeHold::REQUIRED, true );
		update_option( SiteOrigin::OPTION, 'old.example.com', true );
		self::queue( 1 );

		$state = self::data( self::call( 'GET', '/settings' ) );
		self::assertSame( array( true, 'old.example.com', false ), array( $state['resume_required'], $state['origin']['recorded'], $state['origin']['matches'] ) );

		self::assertSame( 409, self::call( 'PATCH', '/settings', array( 'acknowledge_resume' => true ) )->get_status() );
		self::assertSame( 409, self::call( 'PATCH', '/settings', array( 'record_origin' => true ) )->get_status() );
		self::assertSame( array( ResumeHold::REQUIRED, 'old.example.com' ), array( get_option( ResumeHold::OPTION ), get_option( SiteOrigin::OPTION ) ) );

		$released = self::data(
			self::call(
				'PATCH',
				'/settings',
				array(
					'acknowledge_resume' => true,
					'record_origin'      => true,
					'waiting'            => 'send',
				)
			)
		);
		self::assertSame( array( false, SiteOrigin::current(), true, 1 ), array( $released['resume_required'], $released['origin']['recorded'], $released['origin']['matches'], $released['waiting'] ) );
	}

	public function test_a_rejected_change_changes_nothing(): void {
		update_option( ResumeHold::OPTION, ResumeHold::REQUIRED, true );
		update_option( SiteOrigin::OPTION, 'old.example.com', true );
		self::queue( 2 );

		$requests = array(
			array(
				'paused'             => true,
				'acknowledge_resume' => true,
			),
			array(
				'paused'        => true,
				'record_origin' => true,
			),
			array(
				'paused'             => true,
				'acknowledge_resume' => true,
				'record_origin'      => true,
			),
		);

		foreach ( $requests as $params ) {
			$response = self::call( 'PATCH', '/settings', $params );

			self::assertSame( array( 409, 'webhook_craft_waiting_choice_required' ), array( $response->get_status(), self::code( $response ) ), (string) wp_json_encode( $params ) );
			self::assertFalse( GlobalPause::is_paused(), 'The pause in a rejected request is not applied.' );
			self::assertSame( array( ResumeHold::REQUIRED, 'old.example.com' ), array( get_option( ResumeHold::OPTION ), get_option( SiteOrigin::OPTION ) ) );
			self::assertSame( 2, self::count_status( DeliveryRecord::QUEUED ) );
		}
	}

	public function test_a_completed_change_is_not_reported_as_failed(): void {
		self::queue( 2 );
		update_option( GlobalPause::OPTION, '1', true );

		// Counting waiting deliveries fails, so only the answer could fail after the change.
		$connection     = $this->connection( array( '/^SELECT COUNT\(\*\) FROM \S*' . preg_quote( Schema::DELIVERIES, '/' ) . '/' ) );
		self::$services = Plugin::rest_services( self::$test_vault, $connection );

		$response = self::call(
			'PATCH',
			'/settings',
			array(
				'paused'  => false,
				'waiting' => 'cancel',
			)
		);

		self::assertSame( 200, $response->get_status(), self::code( $response ) );
		self::assertSame( array( false, null ), array( self::data( $response )['paused'], self::data( $response )['waiting'] ) );
		self::assertSame( 2, self::count_status( DeliveryRecord::CANCELLED ) );
		self::assertSame( 503, self::call( 'GET', '/settings' )->get_status(), 'A read still reports the failure.' );
	}

	public function test_health_reports_without_values(): void {
		self::queue( 1 );

		$health = self::data( self::call( 'GET', '/health' ) );
		self::assertSame( Migrator::CURRENT, $health['schema'] );
		self::assertSame( 1, $health['queue']['waiting'] );
		self::assertIsString( $health['queue']['oldest_waiting_at'] );
		self::assertContains( $health['scheduler']['available'], array( true, false ) );
		self::assertArrayHasKey( 'failures', $health['dispatch'] );
		self::assertSame( array( 'phone' => true ), $health['converters'], 'The test site has mbstring, so phone formatting is available (D57).' );
		self::assertStringNotContainsString( 'http', strtolower( (string) wp_json_encode( $health ) ), 'No URL in health.' );

		// While the schema is not current, health still answers.
		$pending = static fn (): string => '1';
		add_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );
		try {
			$response = self::call( 'GET', '/health', array(), Routes::NAMESPACE );
		} finally {
			remove_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );
		}

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( 'webhook_craft_schema_not_current', null ), array( self::data( $response )['send_gate'], self::data( $response )['queue']['waiting'] ) );
		self::assertNotSame( Migrator::CURRENT, self::data( $response )['schema'] );
	}

	/**
	 * The WP-CLI operations on the site's services.
	 */
	private static function operations(): Operations {
		$vault = self::$test_vault ?? self::vault();

		return new Operations( static fn (): RestServices => Plugin::rest_services( $vault ), self::wpdb(), new SystemClock() );
	}

	public function test_the_cli_pauses_and_resumes_with_the_checks_of_the_settings_screen(): void {
		self::queue( 2 );
		$cli = self::operations();

		$paused = $cli->pause();
		self::assertSame( array( true, 'webhook_craft_paused', 2 ), array( $paused['paused'], $paused['send_gate'], $paused['waiting'] ) );
		self::assertSame( array( 'paused', 'resume_required', 'origin_matches', 'send_gate', 'waiting' ), array_keys( $paused ), 'The site\'s addresses are never printed.' );
		self::assertSame( 2, self::count_status( DeliveryRecord::QUEUED ), 'Pausing cancels nothing.' );

		self::assertSame( 'webhook_craft_confirmation_required', self::code_of( static fn () => $cli->resume( false, 'send', false ) ) );
		self::assertSame( 'webhook_craft_waiting_choice_required', self::code_of( static fn () => $cli->resume( true, null, false ) ) );
		self::assertSame( 'webhook_craft_waiting_choice_invalid', self::code_of( static fn () => $cli->resume( true, 'later', false ) ) );
		self::assertTrue( GlobalPause::is_paused(), 'A refused resume changes nothing.' );

		self::assertTrue( ResumeHold::place() );
		$resumed = $cli->resume( true, 'cancel', false );
		self::assertSame( array( false, false, 0 ), array( $resumed['paused'], $resumed['resume_required'], $resumed['waiting'] ), 'Resuming lifts the pause and acknowledges the hold.' );
		self::assertSame( 2, self::count_status( DeliveryRecord::CANCELLED ) );
	}

	public function test_cli_prune_dry_run_changes_nothing_and_a_pass_stays_in_its_batch(): void {
		self::queue( 3 );
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		$old   = gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS );
		$ids   = array_map( 'intval', self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT id FROM %i ORDER BY id', $table ) ) );
		self::wpdb()->update( $table, array( 'created_at' => $old ), array( 'id' => $ids[0] ) );
		foreach ( array_slice( $ids, 1 ) as $id ) {
			self::wpdb()->update(
				$table,
				array(
					'status'      => DeliveryRecord::DELIVERED,
					'created_at'  => $old,
					'terminal_at' => $old,
				),
				array( 'id' => $id )
			);
		}
		$before = self::wpdb()->get_results( (string) self::wpdb()->prepare( 'SELECT * FROM %i ORDER BY id', $table ), ARRAY_A );

		$preview = self::operations()->prune( true );
		self::assertSame(
			array(
				'waiting_to_expire' => 1,
				'purgeable'         => 2,
				'days'              => DataSettings::DEFAULT_RETENTION_DAYS,
			),
			$preview
		);
		self::assertSame( $before, self::wpdb()->get_results( (string) self::wpdb()->prepare( 'SELECT * FROM %i ORDER BY id', $table ), ARRAY_A ), 'A dry run changes nothing.' );

		$pruned = self::operations()->prune( false );
		self::assertSame( array( 1, 2 ), array( $pruned['waiting_expired'], $pruned['purged'] ) );
		self::assertSame( 1, self::count_status( DeliveryRecord::CANCELLED ) );
		self::assertSame( 1, (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) );
	}

	public function test_cli_reconcile_is_bounded_by_its_limit_and_never_resends(): void {
		self::queue( 3, null, self::now() );
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		// Three sends claimed by a worker that then died: their leases ran out an hour ago.
		$queue = new DeliveryQueue( self::wpdb(), new SystemClock() );
		foreach ( self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT id FROM %i', $table ) ) as $id ) {
			self::assertNotNull( $queue->claim( (int) $id, 60 ) );
		}
		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET lease_until = %s', $table, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		$cli = self::operations();

		foreach ( array( 0, 501 ) as $limit ) {
			self::assertSame( 'webhook_craft_limit_invalid', self::code_of( static fn () => $cli->reconcile( $limit ) ) );
		}

		$pass = $cli->reconcile( 2 );
		self::assertSame( 2, $pass['expired'], 'No more than the limit.' );
		self::assertSame( 2, self::count_status( DeliveryRecord::UNKNOWN ), 'Stuck sends become unknown, never resent.' );
		self::assertSame( 1, self::count_status( DeliveryRecord::SENDING ) );
		self::assertSame( 0, $this->http_calls );
	}

	public function test_health_and_diagnostics_hold_no_url_email_secret_or_body(): void {
		$vault    = self::$test_vault ?? self::vault();
		$flows    = new FlowRepository( self::wpdb(), $vault, new FixedClock() );
		$flow     = $flows->create( 'Diagnostics', 1 );
		$revision = $flows->publish( $flow->id, 'wp.post.published', 1, '{"definition":1}', 0, 1 );
		( new DeliveryRepository( self::wpdb(), $vault, new FixedClock() ) )->enqueue(
			new DeliverySource( $revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ), 'email:buyer@example.test' ),
			'{"url":"https://receiver.example/hook?key=s3cret-query","body":"buyer@example.test"}',
			null,
			'safe_only',
			5
		);
		self::call(
			'POST',
			'/credentials',
			array(
				'name'   => 'Receiver',
				'type'   => 'bearer',
				'secret' => array( 'token' => self::TOKEN ),
			)
		);
		( new DispatchHealth() )->record( 'webhook_craft_schedule_failed' );

		$response = self::call( 'GET', '/diagnostics' );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] ?? null );
		$diagnostics = self::data( $response );
		self::assertSame( array( 'format', 'generated_at', 'versions', 'health' ), array_keys( $diagnostics ) );
		self::assertSame( 'webhook-craft-diagnostics-v1', $diagnostics['format'] );
		self::assertSame( PHP_VERSION, $diagnostics['versions']['php'] );
		self::assertSame( 1, $diagnostics['health']['queue']['waiting'] );
		self::assertSame( 'webhook_craft_schedule_failed', $diagnostics['health']['dispatch']['last_code'] );

		$cli = self::operations()->health();
		self::assertSame( array_keys( $diagnostics['health'] ), array_keys( $cli ), 'The CLI shows the same facts.' );
		$reports = array(
			'diagnostics' => $diagnostics,
			'cli health'  => $cli,
		);
		foreach ( $reports as $label => $report ) {
			$text = strtolower( (string) wp_json_encode( $report ) );
			foreach ( array( 'http', 'receiver.example', '@', 's3cret', strtolower( self::TOKEN ), 'buyer', home_url(), wp_parse_url( home_url(), PHP_URL_HOST ) ) as $needle ) {
				self::assertStringNotContainsString( strtolower( (string) $needle ), $text, $label . ' holds no URL, address, secret or body.' );
			}
		}
	}

	/**
	 * The printed JSON of a command.
	 *
	 * @param RecordingOutput $output Output.
	 * @return array<string, mixed>
	 */
	private static function printed( RecordingOutput $output ): array {
		self::assertCount( 1, $output->lines );
		$printed = json_decode( $output->lines[0], true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $printed );

		return $printed;
	}

	public function test_cli_reconcile_fails_visibly_when_the_queue_cannot_be_read(): void {
		$vault      = self::$test_vault ?? self::vault();
		$connection = $this->connection( array( '/lease_until < /', '/next_attempt_at <= /' ) );
		$output     = new RecordingOutput();
		$command    = new Command( new Operations( static fn (): RestServices => Plugin::rest_services( $vault ), $connection, new SystemClock(), new RecordingScheduler(), new SwitchGate( true ) ), $output );

		$code = self::code_of( static fn () => $command->reconcile( array(), array( 'limit' => '10' ) ) );

		$printed = self::printed( $output );
		self::assertSame( array( 0, 0 ), array( $printed['expired'], $printed['scheduled'] ), 'The counts so far are printed.' );
		self::assertIsArray( $printed['errors'] );
		self::assertNotSame( array(), $printed['errors'] );
		self::assertSame( $printed['errors'][0], $code, 'The command fails with the code of the step that failed.' );
		self::assertMatchesRegularExpression( '/^webhook_craft_[a-z0-9_]+$/', $code );
		self::assertSame( $code, DispatchHealth::read()['last_code'], 'Health records it, as for the scheduled watchdog.' );
	}

	public function test_cli_reconcile_reports_a_refused_schedule_with_its_partial_progress(): void {
		self::queue( 2, null, self::now() );
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		$ids   = array_map( 'intval', self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT id FROM %i ORDER BY id', $table ) ) );
		self::assertNotNull( ( new DeliveryQueue( self::wpdb(), new SystemClock() ) )->claim( $ids[0], 60 ) );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET lease_until = %s WHERE id = %d', $table, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), $ids[0] ) );
		$vault = self::$test_vault ?? self::vault();
		$cli   = static fn ( RecordingScheduler $scheduler, RecordingOutput $output ): Command => new Command( new Operations( static fn (): RestServices => Plugin::rest_services( $vault ), self::wpdb(), new SystemClock(), $scheduler, new SwitchGate( true ) ), $output );

		$refused = new RecordingOutput();
		self::assertSame( 'webhook_craft_schedule_failed', self::code_of( static fn () => $cli( new RecordingScheduler( false ), $refused )->reconcile( array(), array() ) ) );
		$printed = self::printed( $refused );
		self::assertSame( array( 1, 0, array( 'webhook_craft_schedule_failed' ) ), array( $printed['expired'], $printed['scheduled'], $printed['errors'] ), 'The expired lease is reported with the refusal.' );

		$accepted  = new RecordingOutput();
		$scheduler = new RecordingScheduler();
		$cli( $scheduler, $accepted )->reconcile( array(), array() );
		$printed = self::printed( $accepted );
		self::assertSame( array( 0, 1, array() ), array( $printed['expired'], $printed['scheduled'], $printed['errors'] ), 'A pass without failures succeeds.' );
		self::assertSame( $ids[1], $scheduler->deliveries[0][0] ?? null );
		self::assertSame( 0, $this->http_calls );
	}
}
