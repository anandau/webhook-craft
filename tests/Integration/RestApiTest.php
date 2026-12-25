<?php
/**
 * Integration tests for the REST API core.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\CommentSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\UserSamples;
use WPVibes\WebhookCraft\Rest\RestServices;
use WPVibes\WebhookCraft\Rest\Routes;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * `webhook-craft/v1` catalog, flows, samples and preview (ARCHITECTURE.md §13; ADR-0019).
 * The production routes are used for authorization and availability; the same routes under a
 * test namespace, with a vault over a synthetic key, for everything that stores flows. No test
 * sends a request: WordPress HTTP is short-circuited and must stay unused.
 */
final class RestApiTest extends IntegrationTestCase {

	private const TEST_NAMESPACE = 'webhook-craft-test/v1';

	/**
	 * The vault behind the test routes, over a synthetic key for this run.
	 *
	 * @var Vault|null
	 */
	private static ?Vault $test_vault = null;

	/**
	 * Services that replace the test routes' own for one test (another vault, or a database
	 * that injects failures).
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
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::$test_vault ??= self::vault();
		$vault              = self::$test_vault;

		// The server keeps its routes for the whole run; WordPress allows registering after
		// `rest_api_init` has fired once.
		if ( ! isset( rest_get_server()->get_routes()[ '/' . self::TEST_NAMESPACE . '/flows' ] ) ) {
			( new Routes( static fn () => self::$services ?? Plugin::rest_services( $vault ), self::TEST_NAMESPACE ) )->routes();
		}

		add_filter( 'pre_http_request', array( $this, 'no_http' ) );

		$this->admin = self::user( 'administrator' );
		wp_set_current_user( $this->admin );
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
	 *
	 * @return \WP_Error
	 */
	public function no_http(): \WP_Error {
		++$this->http_calls;

		return new \WP_Error( 'webhook_craft_test_no_http', 'No HTTP in tests.' );
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_' . $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		return self::created( $id );
	}

	/**
	 * The ID WordPress returned for a new user or post.
	 *
	 * @param int|\WP_Error $id ID, or the error.
	 * @throws \RuntimeException When creating failed.
	 */
	private static function created( int|\WP_Error $id ): int {
		if ( ! is_int( $id ) ) {
			throw new \RuntimeException( 'Creating a test fixture failed.' );
		}

		return $id;
	}

	/**
	 * Runs a request.
	 *
	 * @param string               $method    Method.
	 * @param string               $route     Route below the namespace.
	 * @param array<string, mixed> $params    Parameters: query for GET and DELETE, JSON body otherwise.
	 * @param string               $prefix    Namespace.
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
	 * The post-published example definition as JSON text.
	 */
	private static function definition(): string {
		return PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' );
	}

	/**
	 * Creates a flow and returns its detail.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>
	 */
	private static function create( string $name = 'Content index' ): array {
		$response = self::call( 'POST', '/flows', array( 'name' => $name ) );
		self::assertSame( 201, $response->get_status() );

		return self::data( $response );
	}

	/**
	 * Saves a draft and returns the detail.
	 *
	 * @param array<string, mixed> $flow       Flow detail.
	 * @param string               $definition Definition JSON text.
	 * @return array<string, mixed>
	 */
	private static function save( array $flow, string $definition ): array {
		$response = self::call(
			'PATCH',
			'/flows/' . $flow['id'],
			array(
				'lock_version' => $flow['lock_version'],
				'definition'   => $definition,
			)
		);
		self::assertSame( 200, $response->get_status(), self::code( $response ) );

		return self::data( $response );
	}

	/**
	 * Runs a preview of a definition.
	 *
	 * @param string               $definition Definition JSON text.
	 * @param array<string, mixed> $sample     Sample.
	 * @param bool                 $reveal     Whether to ask for personal values.
	 */
	private static function preview( string $definition, array $sample, bool $reveal = false ): WP_REST_Response {
		return self::call(
			'POST',
			'/preview',
			array(
				'definition' => $definition,
				'sample'     => $sample,
				'reveal'     => $reveal,
			)
		);
	}

	/**
	 * A post record sample.
	 *
	 * @param int $id Post ID.
	 * @return array<string, mixed>
	 */
	private static function record( int $id ): array {
		return array(
			'type' => 'post',
			'id'   => $id,
		);
	}

	public function test_every_route_requires_a_login_and_the_capability(): void {
		// Valid arguments, because WordPress checks them before the permission callback.
		$lock   = array( 'lock_version' => 0 );
		$routes = array(
			array( 'GET', '/catalog', array() ),
			array( 'GET', '/flows', array() ),
			array( 'POST', '/flows', array( 'name' => 'Flow' ) ),
			array( 'GET', '/flows/1', array() ),
			array( 'PATCH', '/flows/1', $lock ),
			array( 'DELETE', '/flows/1', $lock ),
			array( 'POST', '/flows/1/publish', $lock ),
			array( 'POST', '/flows/1/enable', $lock ),
			array( 'POST', '/flows/1/disable', $lock ),
			array( 'GET', '/flows/1/revisions', array() ),
			array( 'POST', '/flows/1/duplicate', array() ),
			array( 'POST', '/flows/1/discard', $lock ),
			array( 'GET', '/flows/1/revisions/1', array() ),
			array( 'GET', '/samples', array( 'trigger' => 'wp.post.published' ) ),
			array( 'POST', '/preview', array( 'sample' => array( 'synthetic' => PostSamples::BASIC ) ) ),
		);

		$subscriber = self::user( 'subscriber' );
		$editor     = self::user( 'editor' );

		foreach ( array( Routes::NAMESPACE, self::TEST_NAMESPACE ) as $namespace ) {
			foreach ( $routes as list( $method, $route, $params ) ) {
				wp_set_current_user( 0 );
				self::assertSame( 401, self::call( $method, $route, $params, $namespace )->get_status(), "Logged out: $method $route" );

				foreach ( array( $subscriber, $editor ) as $user ) {
					wp_set_current_user( $user );
					self::assertSame( 403, self::call( $method, $route, $params, $namespace )->get_status(), "Without the capability: $method $route" );
				}
			}
		}
	}

	public function test_nothing_is_created_without_the_capability(): void {
		wp_set_current_user( self::user( 'editor' ) );
		self::assertSame( 403, self::call( 'POST', '/flows', array( 'name' => 'Flow' ) )->get_status() );

		wp_set_current_user( $this->admin );
		self::assertSame( 0, self::data( self::call( 'GET', '/flows' ) )['total'] );
	}

	public function test_routes_are_unavailable_until_the_schema_is_current(): void {
		$pending = static fn (): string => '1';
		add_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );

		try {
			$response = self::call( 'GET', '/flows', array(), Routes::NAMESPACE );
		} finally {
			remove_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );
		}

		self::assertSame( array( 503, 'webhook_craft_schema_not_current' ), array( $response->get_status(), self::code( $response ) ) );
	}

	public function test_the_catalog_lists_definitions_limits_and_samples(): void {
		$catalog = self::data( self::call( 'GET', '/catalog' ) );

		self::assertSame( 1, $catalog['schema_version'] );
		self::assertContains( 'wp.post.published', array_column( $catalog['triggers'], 'id' ) );
		self::assertContains( 'post', array_column( $catalog['providers'], 'id' ) );
		self::assertNotSame( array(), $catalog['transformers'] );
		self::assertNotSame( array(), $catalog['operators'] );
		self::assertSame( array( PostSamples::BASIC => 'Sample post (synthetic)' ), $catalog['samples']['wp.post.published'] );
		self::assertSame( array( PostSamples::BASIC => 'Sample post (synthetic)' ), $catalog['samples']['wp.post.updated'] );
		self::assertSame( UserSamples::labels(), $catalog['samples']['wp.user.registered'] );
		self::assertSame( CommentSamples::labels(), $catalog['samples']['wp.comment.approved'] );
		self::assertContains( 'user', array_column( $catalog['providers'], 'id' ) );
		self::assertContains( 'comment', array_column( $catalog['providers'], 'id' ) );
		self::assertSame( 8, $catalog['limits']['max_attempts'] );
	}

	public function test_a_new_flow_is_a_disabled_flow_without_a_draft(): void {
		$created = self::create();
		$flow    = self::data( self::call( 'GET', '/flows/' . $created['id'] ) );

		self::assertSame( array( false, false, null, 0 ), array( $created['enabled'], $created['has_draft'], $created['active_revision'], $created['lock_version'] ) );
		self::assertArrayNotHasKey( 'definition', $created, 'A write answers with the summary.' );
		self::assertSame( array( false, false, null, null, 'none', array() ), array( $flow['enabled'], $flow['has_draft'], $flow['active_revision'], $flow['definition'], $flow['definition_source'], $flow['issues'] ) );
		self::assertSame( 400, self::call( 'POST', '/flows', array( 'name' => '' ) )->get_status() );
	}

	public function test_a_flow_can_be_created_with_its_draft_in_one_request(): void {
		$flows   = static fn (): int => (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::FLOWS ) );
		$before  = $flows();
		$created = self::call(
			'POST',
			'/flows',
			array(
				'name'       => 'From the wizard',
				'definition' => self::definition(),
			)
		);
		self::assertSame( 201, $created->get_status(), self::code( $created ) );
		$summary = self::data( $created );
		self::assertSame( array( false, true, null, array() ), array( $summary['enabled'], $summary['has_draft'], $summary['active_revision'], $summary['issues'] ) );

		$flow = self::data( self::call( 'GET', '/flows/' . $summary['id'] ) );
		self::assertSame( array( 'From the wizard', 'draft' ), array( $flow['name'], $flow['definition_source'] ) );
		self::assertSame( self::data( self::call( 'GET', '/flows/' . self::save( self::create(), self::definition() )['id'] ) )['definition'], $flow['definition'], 'Kept as canonical text, like a saved draft.' );

		// An incomplete definition is created with its issues; nothing is published.
		$incomplete = self::data(
			self::call(
				'POST',
				'/flows',
				array(
					'name'       => 'Incomplete',
					'definition' => '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}}}',
				)
			)
		);
		self::assertSame( array( true, null ), array( $incomplete['has_draft'], $incomplete['active_revision'] ) );
		self::assertContains( '/destination', array_column( $incomplete['issues'], 'pointer' ) );

		// A definition that is not readable, or not an object, creates nothing.
		$count   = $flows();
		$refused = array(
			'webhook_craft_definition_unreadable' => '{"trigger":',
			'webhook_craft_definition_invalid'    => '[]',
		);
		foreach ( $refused as $code => $text ) {
			$params = array(
				'name'       => 'Broken',
				'definition' => $text,
			);
			self::assertSame( $code, self::code( self::call( 'POST', '/flows', $params ) ) );
		}
		self::assertSame( $count, $flows() );
		self::assertSame( $before + 3, $count );
	}

	public function test_a_draft_is_saved_with_its_issues_and_kept_exactly(): void {
		$flow  = self::create();
		$draft = '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"payload":{"kind":"literal","value":{"price":"12.50","count":9007199254740991,"tags":[],"meta":{},"none":null}}}';

		$written = self::save( $flow, $draft );
		self::assertSame( array( true, $flow['lock_version'] + 1 ), array( $written['has_draft'], $written['lock_version'] ) );
		self::assertNotSame( array(), $written['issues'], 'Incomplete, but saved.' );
		self::assertContains( '/destination', array_column( $written['issues'], 'pointer' ) );

		$saved = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( 'draft', $written['issues'] ), array( $saved['definition_source'], $saved['issues'] ) );
		self::assertStringContainsString( '"price":"12.50"', (string) $saved['definition'], 'A decimal string stays a string.' );
		self::assertStringContainsString( '"count":9007199254740991', (string) $saved['definition'], 'The largest safe integer is kept exactly.' );
		self::assertStringContainsString( '"options":{}', (string) $saved['definition'], 'An empty object stays an object.' );
		self::assertStringContainsString( '"tags":[]', (string) $saved['definition'] );
		self::assertStringContainsString( '"none":null', (string) $saved['definition'] );
		self::assertFalse( strpos( (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT draft_cipher FROM %i', self::wpdb()->prefix . Schema::FLOWS ) ), 'price' ), 'Stored encrypted.' );
	}

	public function test_a_stale_lock_version_changes_nothing(): void {
		$flow  = self::create();
		$saved = self::save( $flow, self::definition() );

		foreach ( array( array( 'PATCH', '' ), array( 'POST', '/publish' ), array( 'POST', '/enable' ), array( 'POST', '/disable' ), array( 'DELETE', '' ) ) as list( $method, $suffix ) ) {
			$response = self::call(
				$method,
				'/flows/' . $flow['id'] . $suffix,
				array(
					'lock_version' => $flow['lock_version'],
					'name'         => 'Renamed',
				)
			);

			self::assertSame( 409, $response->get_status(), "$method $suffix" );
			// Enabling an unpublished flow is refused before the lock is compared.
			self::assertContains( self::code( $response ), array( 'webhook_craft_flow_conflict', 'webhook_craft_flow_not_published' ), "$method $suffix" );
		}

		$current = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( $saved['lock_version'], 'Content index', false, null ), array( $current['lock_version'], $current['name'], $current['enabled'], $current['active_revision'] ) );
		self::assertSame( 400, self::call( 'PATCH', '/flows/' . $flow['id'], array( 'name' => 'No lock' ) )->get_status() );
	}

	public function test_publishing_validates_never_enables_and_enabling_is_separate(): void {
		$flow    = self::create();
		$invalid = self::save( $flow, '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}}}' );

		$rejected = self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $invalid['lock_version'] ) );
		self::assertSame( array( 422, 'webhook_craft_definition_invalid' ), array( $rejected->get_status(), self::code( $rejected ) ) );
		self::assertNotSame( array(), self::data( $rejected )['data']['errors'], 'With the paths to fix.' );

		$fixed     = self::save( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) ), self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $fixed['lock_version'] ) ) );

		self::assertFalse( $published['enabled'], 'Publishing does not enable.' );
		self::assertSame( array( 1, 'wp.post.published', true ), array( $published['active_revision']['revision_no'], $published['active_revision']['trigger_id'], $published['active_revision']['active'] ) );

		$enabled = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/enable', array( 'lock_version' => $published['lock_version'] ) ) );
		self::assertTrue( $enabled['enabled'] );

		$disabled = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/disable', array( 'lock_version' => $enabled['lock_version'] ) ) );
		self::assertFalse( $disabled['enabled'] );

		$revisions = self::data( self::call( 'GET', '/flows/' . $flow['id'] . '/revisions' ) )['items'];
		self::assertSame( array( 1 ), array_column( $revisions, 'revision_no' ) );
	}

	public function test_enabling_needs_a_published_revision(): void {
		$flow = self::create();

		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/enable', array( 'lock_version' => $flow['lock_version'] ) );

		self::assertSame( 409, $response->get_status() );
		self::assertSame( 409, self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $flow['lock_version'] ) )->get_status(), 'Nothing saved to publish.' );
	}

	public function test_the_list_pages_searches_filters_and_holds_no_definition(): void {
		foreach ( array( 'Alpha orders', 'Beta posts', 'Gamma posts' ) as $name ) {
			self::create( $name );
		}

		$page = self::call(
			'GET',
			'/flows',
			array(
				'per_page' => 2,
				'orderby'  => 'name',
			)
		);
		$data = self::data( $page );

		self::assertSame( array( 3, 2, '3', '2' ), array( $data['total'], count( $data['items'] ), $page->get_headers()['X-WP-Total'], $page->get_headers()['X-WP-TotalPages'] ) );
		self::assertSame( array( 'Alpha orders', 'Beta posts' ), array_column( $data['items'], 'name' ) );
		self::assertArrayNotHasKey( 'definition', $data['items'][0] );

		self::assertSame(
			array( 'Beta posts', 'Gamma posts' ),
			array_column(
				self::data(
					self::call(
						'GET',
						'/flows',
						array(
							'search'  => 'posts',
							'orderby' => 'name',
						)
					)
				)['items'],
				'name'
			)
		);
		self::assertSame( 0, self::data( self::call( 'GET', '/flows', array( 'enabled' => true ) ) )['total'] );
		self::assertSame( 400, self::call( 'GET', '/flows', array( 'per_page' => 101 ) )->get_status() );
	}

	/**
	 * The example definition with one delivery setting changed: an unpublished edit.
	 */
	private static function edited(): string {
		$definition = json_decode( self::definition(), false );
		self::assertInstanceOf( \stdClass::class, $definition );
		$definition->delivery->max_attempts = 3;

		return (string) wp_json_encode( $definition );
	}

	/**
	 * IDs of the flows in a view of the list.
	 *
	 * @param string $view View.
	 * @return list<int>
	 */
	private static function view( string $view ): array {
		return array_column( self::data( self::call( 'GET', '/flows', array( 'view' => $view ) ) )['items'], 'id' );
	}

	public function test_only_edits_that_differ_from_the_published_revision_are_unpublished(): void {
		$flow      = self::create();
		$saved     = self::save( $flow, self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $saved['lock_version'] ) ) );

		self::assertFalse( $published['has_draft'], 'The published draft is removed with the publish.' );
		$detail = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( 'active', false ), array( $detail['definition_source'], $detail['has_draft'] ) );

		$same = self::save( $detail, self::definition() );
		self::assertFalse( $same['has_draft'], 'Saving the published text keeps no draft.' );

		// A draft of a flow that was never published is not an unpublished edit.
		self::save( self::create( 'Never published' ), self::definition() );

		$edited = self::save( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) ), self::edited() );
		self::assertTrue( $edited['has_draft'] );
		self::assertSame( array( $flow['id'] ), self::view( 'unpublished' ) );
		self::assertSame( 1, self::data( self::call( 'GET', '/flows' ) )['views']['unpublished'] );

		$reverted = self::save( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) ), self::definition() );
		self::assertFalse( $reverted['has_draft'], 'Reverting the edit leaves nothing to publish.' );
		self::assertSame( array(), self::view( 'unpublished' ) );
		self::assertSame(
			array(
				'all'         => 2,
				'enabled'     => 0,
				'disabled'    => 2,
				'failing'     => 0,
				'unpublished' => 0,
			),
			self::data( self::call( 'GET', '/flows' ) )['views']
		);
	}

	public function test_drafts_kept_from_before_are_removed_once_when_they_equal_the_published_revision(): void {
		$services = Plugin::rest_services( self::$test_vault );
		$flows    = $services->flows;

		// As earlier versions left them: the published text saved again as the draft.
		$leftover = $flows->create( 'Leftover', 1 );
		$services->lifecycle->publish( $leftover->id, self::definition(), 0, 1 );
		$flows->save_draft( $leftover->id, $services->lifecycle->canonical( self::definition() ), 1, 1 );
		$updated = self::data( self::call( 'GET', '/flows/' . $leftover->id ) )['updated_at'];

		$edited = $flows->create( 'Edited', 1 );
		$services->lifecycle->publish( $edited->id, self::definition(), 0, 1 );
		$flows->save_draft( $edited->id, $services->lifecycle->canonical( self::edited() ), 1, 1 );

		$unpublished = $flows->create( 'Unpublished', 1 );
		$flows->save_draft( $unpublished->id, $services->lifecycle->canonical( self::definition() ), 0, 1 );

		delete_option( FlowLifecycle::DRAFTS_CHECKED_OPTION );
		$items = array_column( self::data( self::call( 'GET', '/flows' ) )['items'], null, 'id' );

		self::assertFalse( $items[ $leftover->id ]['has_draft'] );
		self::assertSame( $updated, $items[ $leftover->id ]['updated_at'], 'Nothing the flow does changed.' );
		self::assertTrue( $items[ $edited->id ]['has_draft'] );
		self::assertTrue( $items[ $unpublished->id ]['has_draft'] );
		self::assertSame( 'done', get_option( FlowLifecycle::DRAFTS_CHECKED_OPTION ) );

		// Once done, a later leftover is not looked for again.
		$flows->save_draft( $leftover->id, $services->lifecycle->canonical( self::definition() ), $items[ $leftover->id ]['lock_version'], 1 );
		$unpublished_now = self::view( 'unpublished' );
		sort( $unpublished_now );
		self::assertSame( array( $leftover->id, $edited->id ), $unpublished_now );
	}

	public function test_publishing_other_text_keeps_the_saved_draft(): void {
		$flow  = self::create();
		$saved = self::save( $flow, self::edited() );

		$services = Plugin::rest_services( self::$test_vault );
		$services->lifecycle->publish( $flow['id'], self::definition(), $saved['lock_version'], 1 );

		$detail = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( true, 'draft' ), array( $detail['has_draft'], $detail['definition_source'] ), 'A draft that differs from what was published is kept.' );
	}

	public function test_discarding_returns_the_editor_to_the_published_revision(): void {
		$flow      = self::create();
		$saved     = self::save( $flow, self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $saved['lock_version'] ) ) );
		$live      = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['definition'];

		// Nothing to discard yet.
		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/discard', array( 'lock_version' => $published['lock_version'] ) );
		self::assertSame( array( 409, 'webhook_craft_nothing_to_discard' ), array( $response->get_status(), self::code( $response ) ) );

		$edited = self::save( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) ), self::edited() );

		// A stale lock changes nothing.
		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/discard', array( 'lock_version' => $published['lock_version'] ) );
		self::assertSame( 409, $response->get_status() );
		self::assertTrue( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['has_draft'] );

		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/discard', array( 'lock_version' => $edited['lock_version'] ) );
		self::assertSame( 200, $response->get_status(), self::code( $response ) );
		self::assertSame( array( false, $published['active_revision']['id'] ), array( self::data( $response )['has_draft'], self::data( $response )['active_revision']['id'] ) );

		$detail = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( 'active', $live ), array( $detail['definition_source'], $detail['definition'] ) );
	}

	public function test_a_flow_never_published_has_no_draft_to_discard(): void {
		$flow     = self::create();
		$saved    = self::save( $flow, self::definition() );
		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/discard', array( 'lock_version' => $saved['lock_version'] ) );

		self::assertSame( array( 409, 'webhook_craft_never_published' ), array( $response->get_status(), self::code( $response ) ) );
		self::assertTrue( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['has_draft'] );
	}

	public function test_a_revision_is_read_only_through_its_own_flow(): void {
		$flow      = self::create();
		$saved     = self::save( $flow, self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $saved['lock_version'] ) ) );
		$revision  = $published['active_revision']['id'];

		$response = self::call( 'GET', '/flows/' . $flow['id'] . '/revisions/' . $revision );
		self::assertSame( 200, $response->get_status(), self::code( $response ) );
		$data = self::data( $response );
		self::assertSame( array( $revision, 1, true ), array( $data['id'], $data['revision_no'], $data['active'] ) );
		self::assertSame( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['definition'], $data['definition'] );

		// Another flow's revision, or one that does not exist, is not found.
		$other = self::create( 'Other' );
		foreach ( array( '/flows/' . $other['id'] . '/revisions/' . $revision, '/flows/' . $flow['id'] . '/revisions/999999' ) as $route ) {
			$response = self::call( 'GET', $route );
			self::assertSame( array( 404, 'webhook_craft_revision_not_found' ), array( $response->get_status(), self::code( $response ) ), $route );
		}
	}

	public function test_the_list_filters_by_enabled_state_and_rejects_unknown_views(): void {
		$on    = self::create( 'On' );
		$saved = self::save( $on, self::definition() );
		$on    = self::data( self::call( 'POST', '/flows/' . $on['id'] . '/publish', array( 'lock_version' => $saved['lock_version'] ) ) );
		self::call( 'POST', '/flows/' . $on['id'] . '/enable', array( 'lock_version' => $on['lock_version'] ) );
		$off = self::create( 'Off' );

		self::assertSame( array( $on['id'] ), self::view( 'enabled' ) );
		self::assertSame( array( $off['id'] ), self::view( 'disabled' ) );
		self::assertSame( 400, self::call( 'GET', '/flows', array( 'view' => 'broken' ) )->get_status() );
	}

	public function test_a_copy_is_a_disabled_unpublished_flow_with_the_same_definition(): void {
		$flow      = self::create( 'Orders to CRM' );
		$saved     = self::save( $flow, self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $saved['lock_version'] ) ) );
		self::call( 'POST', '/flows/' . $flow['id'] . '/enable', array( 'lock_version' => $published['lock_version'] ) );

		// A published flow without a draft is copied from its revision.
		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/duplicate' );
		self::assertSame( 201, $response->get_status(), self::code( $response ) );
		$copy = self::data( self::call( 'GET', '/flows/' . self::data( $response )['id'] ) );
		self::assertSame( array( 'Orders to CRM (copy)', false, null, true, 'draft' ), array( $copy['name'], $copy['enabled'], $copy['active_revision'], $copy['has_draft'], $copy['definition_source'] ) );
		self::assertSame( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['definition'], $copy['definition'] );

		// With unpublished edits, the copy takes the edits.
		$edited = self::save( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) ), self::edited() );
		$copy   = self::data( self::call( 'GET', '/flows/' . self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/duplicate' ) )['id'] ) );
		self::assertSame( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['definition'], $copy['definition'] );
		self::assertTrue( $edited['has_draft'] );

		// A flow with nothing saved is copied empty.
		$empty = self::data( self::call( 'POST', '/flows/' . self::create( 'Empty' )['id'] . '/duplicate' ) );
		self::assertSame( array( 'Empty (copy)', false ), array( $empty['name'], $empty['has_draft'] ) );

		self::assertSame( 404, self::call( 'POST', '/flows/999999/duplicate' )->get_status() );
	}

	public function test_a_copy_of_a_long_name_is_shortened_on_a_whole_character(): void {
		$long = str_repeat( 'é', 95 ) . 'x';
		self::assertSame( 191, strlen( $long ) );

		$copy = self::data( self::call( 'POST', '/flows/' . self::create( $long )['id'] . '/duplicate' ) );

		self::assertLessThanOrEqual( 191, strlen( $copy['name'] ) );
		self::assertStringEndsWith( 'é (copy)', $copy['name'] );
		self::assertSame( 1, preg_match( '//u', $copy['name'] ) );
	}

	public function test_a_deleted_flow_is_gone_from_the_api(): void {
		$flow = self::create();

		$deleted = self::call( 'DELETE', '/flows/' . $flow['id'], array( 'lock_version' => $flow['lock_version'] ) );

		self::assertSame( 200, $deleted->get_status() );
		self::assertSame( array( 404, 'webhook_craft_flow_not_found' ), array( self::call( 'GET', '/flows/' . $flow['id'] )->get_status(), self::code( self::call( 'GET', '/flows/' . $flow['id'] ) ) ) );
		self::assertSame( 0, self::data( self::call( 'GET', '/flows' ) )['total'] );
	}

	public function test_a_synthetic_preview_compiles_and_masks_the_request_without_storing_anything(): void {
		$response = self::call(
			'POST',
			'/preview',
			array(
				'definition' => str_replace( 'https://example.com/content-index', 'https://hooks.example.com/catch/secret-token?key=abc', self::definition() ),
				'sample'     => array( 'synthetic' => PostSamples::BASIC ),
			)
		);
		$preview  = self::data( $response );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( true, true, false, array() ), array( $preview['valid'], $preview['matched'], $preview['redacted'], $preview['errors'] ) );
		self::assertSame( '{"event":"post_published","id":1042,"title":"Spring collection is here","url":"https://example.com/spring-collection-is-here/","published_at":"2026-03-20T09:30:00Z"}', $preview['payload_json'] );
		self::assertSame( array( 'POST', 'https://hooks.example.com/…?…', 'application/json' ), array( $preview['request']['method'], $preview['request']['url_masked'], $preview['request']['content_type'] ) );
		self::assertStringNotContainsString( 'secret-token', (string) wp_json_encode( $preview ) );
		self::assertNotSame( array(), $preview['trace'] );

		foreach ( array( Schema::FLOWS, Schema::DELIVERIES, Schema::ATTEMPTS ) as $table ) {
			self::assertSame( '0', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . $table ) ), $table );
		}
	}

	public function test_a_preview_of_a_saved_draft_and_of_an_invalid_definition(): void {
		$flow = self::save( self::create(), self::definition() );

		$saved = self::data(
			self::call(
				'POST',
				'/preview',
				array(
					'flow_id'      => $flow['id'],
					'lock_version' => $flow['lock_version'],
					'sample'       => array( 'synthetic' => PostSamples::BASIC ),
				)
			)
		);
		self::assertTrue( $saved['matched'] );

		$invalid = self::data( self::preview( '{"schema_version":1}', array( 'synthetic' => PostSamples::BASIC ) ) );
		self::assertSame( array( false, null ), array( $invalid['valid'], $invalid['matched'] ) );
		self::assertNotSame( array(), $invalid['errors'] );

		$decimal = self::preview( str_replace( '"max_attempts": 5', '"max_attempts": 5.0', self::definition() ), array( 'synthetic' => PostSamples::BASIC ) );
		self::assertSame( array( 400, 'webhook_craft_definition_unreadable' ), array( $decimal->get_status(), self::code( $decimal ) ), 'A definition holds no non-integer number.' );

		$unreadable = self::preview( '{"a":1,"a":2}', array( 'synthetic' => PostSamples::BASIC ) );
		self::assertSame( array( 400, 'webhook_craft_definition_unreadable' ), array( $unreadable->get_status(), self::code( $unreadable ) ) );

		$unknown = self::data( self::preview( self::definition(), array( 'synthetic' => 'synthetic.post.unknown' ) ) );
		self::assertSame( 'webhook_craft_sample_unavailable', $unknown['errors'][0]['code'] );
	}

	/**
	 * A preview of a stored flow.
	 *
	 * @param int      $flow_id Flow ID.
	 * @param int|null $lock    Lock version; null sends none.
	 */
	private static function stored_preview( int $flow_id, ?int $lock ): WP_REST_Response {
		$params = array(
			'flow_id' => $flow_id,
			'sample'  => array( 'synthetic' => PostSamples::BASIC ),
		);
		if ( null !== $lock ) {
			$params['lock_version'] = $lock;
		}

		return self::call( 'POST', '/preview', $params );
	}

	public function test_a_stored_preview_is_bound_to_the_version_the_caller_read(): void {
		$flow = self::save( self::create(), self::definition() );

		$missing = self::stored_preview( $flow['id'], null );
		self::assertSame( array( 400, 'webhook_craft_lock_version_required' ), array( $missing->get_status(), self::code( $missing ) ) );

		$stale = self::stored_preview( $flow['id'], $flow['lock_version'] - 1 );
		self::assertSame( array( 409, 'webhook_craft_flow_conflict' ), array( $stale->get_status(), self::code( $stale ) ) );

		self::assertSame( 200, self::stored_preview( $flow['id'], $flow['lock_version'] )->get_status() );

		// Another editor saves while the draft is being read: a conflict, never their draft.
		$connection         = $this->connection();
		$connection->before = array(
			'/^SELECT draft_cipher/' => static function () use ( $flow ): void {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET lock_version = lock_version + 1 WHERE id = %d', self::wpdb()->prefix . Schema::FLOWS, $flow['id'] ) );
			},
		);
		self::$services     = Plugin::rest_services( self::$test_vault, $connection );

		$raced = self::stored_preview( $flow['id'], $flow['lock_version'] );
		self::assertSame( array( 409, 'webhook_craft_flow_conflict' ), array( $raced->get_status(), self::code( $raced ) ) );
	}

	public function test_a_committed_publish_succeeds_although_later_reads_fail(): void {
		$flow = self::save( self::create(), self::definition() );

		// Once the publish commits, every read of the plugin's flow tables fails.
		$connection         = $this->connection();
		$connection->before = array(
			'/^COMMIT/' => static function () use ( $connection ): void {
				$connection->fail[] = '/' . preg_quote( self::wpdb()->prefix . Schema::FLOWS, '/' ) . '|' . preg_quote( self::wpdb()->prefix . Schema::REVISIONS, '/' ) . '/';
			},
		);
		self::$services     = Plugin::rest_services( self::$test_vault, $connection );

		$response  = self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $flow['lock_version'] ) );
		$published = self::data( $response );

		self::assertSame( 200, $response->get_status(), self::code( $response ) );
		self::assertSame( array( $flow['lock_version'] + 1, 1, false ), array( $published['lock_version'], $published['active_revision']['revision_no'], $published['enabled'] ) );

		self::$services = null;
		$stored         = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( array( $published['lock_version'], $published['active_revision']['id'] ), array( $stored['lock_version'], $stored['active_revision']['id'] ), 'The response matches what was written.' );
	}

	public function test_disabling_needs_no_readable_definition(): void {
		$flow      = self::save( self::create(), self::definition() );
		$published = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/publish', array( 'lock_version' => $flow['lock_version'] ) ) );
		$enabled   = self::data( self::call( 'POST', '/flows/' . $flow['id'] . '/enable', array( 'lock_version' => $published['lock_version'] ) ) );
		self::assertTrue( $enabled['enabled'] );

		// A different key can read no draft or revision of this flow.
		self::$services = Plugin::rest_services( self::vault() );

		$response = self::call( 'POST', '/flows/' . $flow['id'] . '/disable', array( 'lock_version' => $enabled['lock_version'] ) );
		self::assertSame( 200, $response->get_status(), self::code( $response ) );
		self::assertSame( array( false, $enabled['lock_version'] + 1 ), array( self::data( $response )['enabled'], self::data( $response )['lock_version'] ) );
		self::assertSame( 503, self::call( 'GET', '/flows/' . $flow['id'] )->get_status(), 'Reading the definition still needs the key.' );

		self::$services = null;
		self::assertFalse( self::data( self::call( 'GET', '/flows/' . $flow['id'] ) )['enabled'] );
	}

	public function test_revision_history_pages_past_one_hundred(): void {
		$flow = self::create();
		$repo = new FlowRepository( self::wpdb(), self::$test_vault ?? self::vault(), new FixedClock() );
		for ( $lock = 0; $lock < 101; $lock++ ) {
			$repo->publish( (int) $flow['id'], 'wp.post.published', 1, '{"n":' . $lock . '}', $lock, $this->admin );
		}

		$first = self::call(
			'GET',
			'/flows/' . $flow['id'] . '/revisions',
			array(
				'per_page' => 100,
				'page'     => 1,
			)
		);
		$last  = self::data(
			self::call(
				'GET',
				'/flows/' . $flow['id'] . '/revisions',
				array(
					'per_page' => 100,
					'page'     => 2,
				)
			)
		);

		self::assertSame( array( 101, 2, 100, 101 ), array( self::data( $first )['total'], self::data( $first )['total_pages'], count( self::data( $first )['items'] ), self::data( $first )['items'][0]['revision_no'] ) );
		self::assertSame( array( '101', '2' ), array( $first->get_headers()['X-WP-Total'], $first->get_headers()['X-WP-TotalPages'] ) );
		self::assertSame( array( 1 ), array_column( $last['items'], 'revision_no' ), 'The first revision is still reachable.' );
		self::assertSame( 400, self::call( 'GET', '/flows/' . $flow['id'] . '/revisions', array( 'per_page' => 101 ) )->get_status() );
	}

	public function test_a_record_preview_needs_read_access_and_reveal_needs_the_capability(): void {
		$post = self::created(
			wp_insert_post(
				array(
					'post_title'  => 'Real post',
					'post_status' => 'publish',
					'post_type'   => 'post',
				)
			)
		);

		$preview = self::data( self::preview( self::definition(), self::record( $post ) ) );
		self::assertTrue( $preview['matched'] );
		self::assertStringContainsString( 'Real post', (string) $preview['payload_json'] );

		$private = self::created(
			wp_insert_post(
				array(
					'post_title'  => 'Someone else\'s private post',
					'post_status' => 'private',
					'post_type'   => 'post',
					'post_author' => $this->admin,
				)
			)
		);

		$author = self::user( 'author' );
		( new \WP_User( $author ) )->add_cap( Capabilities::MANAGE_FLOWS );
		wp_set_current_user( $author );

		$denied = self::preview( self::definition(), self::record( $private ) );
		self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $denied->get_status(), self::code( $denied ) ) );

		$reveal = self::preview( self::definition(), array( 'synthetic' => PostSamples::BASIC ), true );
		self::assertSame( array( 403, 'webhook_craft_reveal_not_authorized' ), array( $reveal->get_status(), self::code( $reveal ) ) );

		$samples = self::data( self::call( 'GET', '/samples', array( 'trigger' => 'wp.post.published' ) ) )['items'];
		self::assertSame( 'synthetic', $samples[0]['kind'] );
		self::assertNotContains( $private, array_column( $samples, 'id' ), 'Only records the user may read.' );
		self::assertContains( $post, array_column( $samples, 'id' ) );
	}

	public function test_personal_values_from_a_real_record_are_withheld_without_reveal(): void {
		$post = self::created(
			wp_insert_post(
				array(
					'post_title'  => 'Authored post',
					'post_status' => 'publish',
					'post_type'   => 'post',
					'post_author' => $this->admin,
				)
			)
		);

		$definition = str_replace( '"ref": "post.title"', '"ref": "post.author_id"', self::definition() );

		$withheld = self::data( self::preview( $definition, self::record( $post ) ) );
		self::assertSame( array( true, null ), array( $withheld['redacted'], $withheld['payload_json'] ) );
		self::assertNull( $withheld['request']['body'] );

		$revealed = self::data( self::preview( $definition, self::record( $post ), true ) );
		self::assertFalse( $revealed['redacted'] );
		self::assertStringContainsString( '"title":' . $this->admin, (string) $revealed['payload_json'] );
	}

	/**
	 * A record sample of a type.
	 *
	 * @param string $type Record type.
	 * @param int    $id   Record ID.
	 * @return array<string, mixed>
	 */
	private static function sample_of( string $type, int $id ): array {
		return array(
			'type' => $type,
			'id'   => $id,
		);
	}

	/**
	 * A definition on a trigger with one field in its payload.
	 *
	 * @param string $trigger Trigger ID.
	 * @param string $field   Field ID.
	 */
	private static function field_definition( string $trigger, string $field ): string {
		$definition = json_decode( self::definition(), true );
		self::assertIsArray( $definition );
		$definition['trigger'] = array(
			'id'      => $trigger,
			'options' => new \stdClass(),
		);
		$definition['payload'] = array(
			'kind'    => 'object',
			'entries' => array(
				array(
					'key'   => 'value',
					'value' => array(
						'kind' => 'field',
						'ref'  => $field,
					),
				),
			),
		);

		return (string) wp_json_encode( $definition );
	}

	public function test_user_and_comment_samples_need_permission_to_edit_that_record(): void {
		$own_post   = self::created(
			wp_insert_post(
				array(
					'post_title'  => 'Admin post',
					'post_status' => 'publish',
				)
			)
		);
		$admin_note = wp_insert_comment(
			array(
				'comment_post_ID'  => $own_post,
				'comment_author'   => 'Synthetic author',
				'comment_content'  => 'On the administrator\'s post',
				'comment_approved' => 1,
			)
		);
		self::assertIsInt( $admin_note );
		$user    = self::field_definition( 'wp.user.registered', 'user.display_name' );
		$comment = self::field_definition( 'wp.comment.approved', 'comment.content' );

		$admin_user = self::data( self::preview( $user, self::sample_of( 'user', $this->admin ) ) );
		self::assertTrue( $admin_user['matched'] );
		$admin_comment = self::data( self::preview( $comment, self::sample_of( 'comment', $admin_note ) ) );
		self::assertTrue( $admin_comment['redacted'], 'Comment content is personal data.' );
		self::assertStringContainsString( 'On the administrator', (string) self::data( self::preview( $comment, self::sample_of( 'comment', $admin_note ), true ) )['payload_json'] );

		$author = self::user( 'author' );
		( new \WP_User( $author ) )->add_cap( Capabilities::MANAGE_FLOWS );
		wp_set_current_user( $author );

		$denied_user = self::preview( $user, self::sample_of( 'user', $this->admin ) );
		self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $denied_user->get_status(), self::code( $denied_user ) ) );
		$denied_comment = self::preview( $comment, self::sample_of( 'comment', $admin_note ) );
		self::assertSame( array( 403, 'webhook_craft_sample_not_authorized' ), array( $denied_comment->get_status(), self::code( $denied_comment ) ) );
		self::assertSame( 200, self::preview( $user, self::sample_of( 'user', $author ) )->get_status(), 'A user may use their own record.' );

		$users = self::data( self::call( 'GET', '/samples', array( 'trigger' => 'wp.user.registered' ) ) )['items'];
		self::assertSame( array( 'synthetic', UserSamples::BASIC ), array( $users[0]['kind'], $users[0]['id'] ) );
		self::assertNotContains( $this->admin, array_column( $users, 'id' ), 'Only users the user may edit.' );
		self::assertContains( $author, array_column( $users, 'id' ) );

		$comments = self::data( self::call( 'GET', '/samples', array( 'trigger' => 'wp.comment.approved' ) ) )['items'];
		self::assertSame( array( 'synthetic', CommentSamples::BASIC ), array( $comments[0]['kind'], $comments[0]['id'] ) );
		self::assertNotContains( $admin_note, array_column( $comments, 'id' ), 'Only comments the user may edit.' );

		$unknown = self::preview( $user, self::sample_of( 'term', 1 ) );
		self::assertSame( 400, $unknown->get_status() );
	}
}
