<?php
/**
 * AI assistant integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AiSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AiRequests;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Integrations\Ai\AiAvailability;
use WPVibes\WebhookCraft\Integrations\Ai\AiFailure;
use WPVibes\WebhookCraft\Integrations\Ai\CandidateCleaner;
use WPVibes\WebhookCraft\Integrations\Ai\ProposalPrompt;
use WPVibes\WebhookCraft\Integrations\Ai\ProposeFlow;
use WPVibes\WebhookCraft\Integrations\Ai\WpAiClientGateway;
use WPVibes\WebhookCraft\Rest\RestServices;
use WPVibes\WebhookCraft\Rest\Routes;
use WordPress\AiClient\AiClient;
use WP_Connector_Registry;
use WPVibes\WebhookCraft\Tests\Support\Ai\FakeAiDirectory;
use WPVibes\WebhookCraft\Tests\Support\Ai\FakeAiModel;
use WPVibes\WebhookCraft\Tests\Support\Ai\FakeAiProvider;
use WPVibes\WebhookCraft\Tests\Support\FakeModelGateway;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * The proposal service and route with a fake provider (ADR-0032): it never writes a flow,
 * never sends a destination or a record to the provider, keeps no text, and honours the
 * hourly limit. No request is ever sent.
 */
final class AiAssistantTest extends IntegrationTestCase {

	private const TEST_NAMESPACE = 'webhook-craft-ai-test/v1';

	private const DESTINATION = 'https://example.com/content-index';

	private const REMINDER = 'Enter the destination URL, and its authentication if the receiver needs it.';

	/**
	 * Vault shared by the tests.
	 *
	 * @var Vault|null
	 */
	private static ?Vault $test_vault = null;

	/**
	 * The fake provider the route uses.
	 *
	 * @var FakeModelGateway
	 */
	private static FakeModelGateway $gateway;

	/**
	 * The availability state the route sees.
	 *
	 * @var string
	 */
	private static string $state = AiAvailability::READY;

	/**
	 * HTTP requests attempted.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::$test_vault ??= self::vault();
		$vault              = self::$test_vault;
		self::$gateway      = new FakeModelGateway( array() );
		self::$state        = AiAvailability::READY;

		if ( ! isset( rest_get_server()->get_routes()[ '/' . self::TEST_NAMESPACE . '/ai/proposals' ] ) ) {
			( new Routes(
				static fn () => Plugin::rest_services( $vault ),
				self::TEST_NAMESPACE,
				static fn ( RestServices $services ): ProposeFlow => new ProposeFlow( $services->flows, $services->lifecycle, $services->catalog, new AiRequests( self::wpdb(), new SystemClock() ), self::$gateway ),
				static fn (): string => self::$state
			) )->routes();
		}

		add_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		delete_option( AiSettings::OPTION );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http_calls, 'No request is ever sent.' );
		parent::tearDown();
	}

	public function no_http(): \WP_Error {
		++$this->http_calls;

		return new \WP_Error( 'http_blocked' );
	}

	public function test_the_settings_show_the_assistant_off_by_default_and_save_the_switch(): void {
		$settings = self::data( self::call( 'GET', '/settings' ) );

		self::assertFalse( $settings['ai_assistant']['enabled'] );
		self::assertContains( $settings['ai_assistant']['state'], array( AiAvailability::UNSUPPORTED_WORDPRESS, AiAvailability::DISABLED_BY_SITE, AiAvailability::NO_PROVIDER, AiAvailability::SWITCHED_OFF ) );
		self::assertIsArray( $settings['ai_assistant']['providers'] );

		$saved = self::data( self::call( 'PATCH', '/settings', array( 'ai_assistant' => true ) ) );
		self::assertTrue( $saved['ai_assistant']['enabled'] );
		self::assertTrue( AiSettings::enabled() );
		self::assertNotSame( AiAvailability::SWITCHED_OFF, AiAvailability::state(), 'Once on, the state is no longer switched off.' );

		self::data( self::call( 'PATCH', '/settings', array( 'retention_days' => 30 ) ) );
		self::assertTrue( AiSettings::enabled(), 'A change that leaves the switch out keeps it.' );
	}

	public function test_the_route_needs_both_capabilities_and_a_ready_assistant(): void {
		wp_set_current_user( self::user( 'editor' ) );
		self::assertSame( 403, self::propose( 'Send new posts' )->get_status() );

		wp_set_current_user( self::user( 'administrator' ) );
		self::$state = AiAvailability::SWITCHED_OFF;
		$response    = self::propose( 'Send new posts' );
		self::assertSame( 503, $response->get_status() );
		self::assertSame( AiFailure::UNAVAILABLE, self::code( $response ) );
		self::assertSame( AiAvailability::SWITCHED_OFF, self::data( $response )['data']['state'] );
		self::assertSame( array(), self::$gateway->requests );
		self::assertSame( 0, self::rows(), 'A refused request is not counted.' );
	}

	public function test_a_new_flow_proposal_is_cleaned_validated_and_never_saved(): void {
		$candidate     = self::without_destination( self::definition() );
		$with_extra    = substr( $candidate, 0, -1 ) . ',"destination":{"url":"https://evil.example/hook","method":"POST"}}';
		self::$gateway = new FakeModelGateway( array( array( 'reply' => FakeModelGateway::reply( $with_extra, array( 'Posts only' ), array( 'Choose a CRM' ) ) ) ) );

		$response = self::propose( 'Send each new post to my CRM' );
		self::assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$proposal = self::data( $response );

		self::assertSame( ProposeFlow::SCHEMA_VERSION, $proposal['schema_version'] );
		self::assertSame( 'new_flow', $proposal['target'] );
		self::assertNull( $proposal['flow_id'] );
		self::assertNull( $proposal['base_lock_version'] );
		self::assertNull( $proposal['diff'] );
		self::assertFalse( $proposal['destination_configured'] );
		self::assertStringNotContainsString( 'evil.example', $proposal['candidate_json'] );
		self::assertSame( array( CandidateCleaner::DESTINATION_IGNORED ), array_column( $proposal['warnings'], 'code' ) );
		self::assertSame( array( 'Posts only' ), $proposal['assumptions'] );
		self::assertSame( array( self::REMINDER, 'Choose a CRM' ), $proposal['unresolved'], 'The destination reminder comes first, from the plugin.' );
		self::assertNotSame( array(), $proposal['issues'], 'Without a destination the draft is not ready to publish.' );
		self::assertSame(
			array(
				'id'   => 'fake',
				'name' => 'Fake provider',
			),
			$proposal['provider']
		);

		self::assertSame( '0', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::FLOWS ) ), 'No flow is created.' );

		$prompt = self::$gateway->requests[0]->prompt;
		self::assertStringContainsString( 'Send each new post to my CRM', $prompt );
		self::assertStringContainsString( 'wp.post.published', $prompt, 'The catalog is sent.' );
		self::assertStringNotContainsString( home_url(), $prompt, 'The site address is never sent.' );
		self::assertStringNotContainsString( (string) get_option( 'admin_email' ), $prompt );
		self::assertStringNotContainsString( '"destination"', self::block( $prompt, 'flow_schema' ), 'The schema has no destination.' );
		self::assertSame( 4000, self::$gateway->requests[0]->max_tokens );
		self::assertSame( 60.0, self::$gateway->requests[0]->timeout );

		$row = self::wpdb()->get_row( (string) self::wpdb()->prepare( 'SELECT * FROM %i', self::wpdb()->prefix . Schema::AI_REQUESTS ), ARRAY_A );
		self::assertIsArray( $row );
		self::assertSame( array( 'new_flow', null, AiRequests::OK, 'fake', 'fake-model-1', '100', '50' ), array( $row['target'], $row['flow_id'], $row['outcome'], $row['provider'], $row['model'], (string) $row['prompt_tokens'], (string) $row['completion_tokens'] ) );
		self::assertStringNotContainsString( 'CRM', (string) wp_json_encode( $row ), 'No text is kept.' );
	}

	public function test_an_existing_draft_is_sent_without_its_destination_and_diffed(): void {
		$flow = self::create_flow( self::definition() );

		$changed       = str_replace( '"post_published"', '"post_live"', self::without_destination( self::definition() ) );
		self::$gateway = new FakeModelGateway( array( array( 'reply' => FakeModelGateway::reply( $changed ) ) ) );

		$proposal = self::data( self::propose( 'Rename the event', 'existing_draft', $flow['id'], $flow['lock_version'] ) );

		$prompt = self::$gateway->requests[0]->prompt;
		self::assertStringNotContainsString( 'example.com', $prompt, 'The destination is never sent.' );
		self::assertStringContainsString( 'post_published', self::block( $prompt, 'current_definition' ) );

		self::assertSame( $flow['lock_version'], $proposal['base_lock_version'] );
		self::assertTrue( $proposal['destination_configured'], 'The destination is kept.' );
		self::assertSame( array(), $proposal['unresolved'], 'No reminder while a destination is configured.' );
		self::assertStringNotContainsString( 'example.com', $proposal['candidate_json'] );
		self::assertSame(
			array(
				array(
					'op'      => 'change',
					'pointer' => '/payload/entries/0/value/value',
				),
			),
			$proposal['diff']['operations']
		);
		self::assertSame( array(), $proposal['issues'] );

		$after = self::data( self::call( 'GET', '/flows/' . $flow['id'] ) );
		self::assertSame( $flow['lock_version'], $after['lock_version'], 'The flow is not changed.' );
	}

	public function test_the_catalog_sent_keeps_the_item_fields_of_lists_and_nothing_else(): void {
		$item    = static fn ( string $id, string $type, bool $nullable ): array => array(
			'id'          => $id,
			'label'       => $id,
			'type'        => $type,
			'nullable'    => $nullable,
			'sensitivity' => 'standard',
			'description' => 'Item ' . $id,
			'sample'      => 'SECRET-SAMPLE',
		);
		$catalog = array(
			'triggers'     => array(
				array(
					'id'        => 'demo.order.paid',
					'label'     => 'Paid',
					'providers' => array( 'order' ),
					'samples'   => array( 'SECRET-SAMPLE' ),
				),
			),
			'providers'    => array(
				array(
					'id'     => 'order',
					'fields' => array(
						array(
							'id'          => 'order.items',
							'label'       => 'Items',
							'type'        => 'array',
							'nullable'    => false,
							'sensitivity' => 'standard',
							'description' => 'Line items',
							'item_type'   => 'object',
							'item_schema' => array(
								$item( 'item.name', 'string', false ),
								$item( 'item.sku', 'string', true ),
								array_merge(
									$item( 'item.meta', 'array', false ),
									array(
										'item_type'   => 'object',
										'item_schema' => array( $item( 'meta.key', 'string', false ) ),
									)
								),
							),
						),
					),
				),
			),
			'transformers' => array(),
			'operators'    => array(),
		);

		$sent = json_decode( self::block( ProposalPrompt::request( 'Send paid orders', ProposalPrompt::NEW_FLOW, $catalog, null, null, null )->prompt, 'catalog' ), true );
		self::assertIsArray( $sent );
		$items = $sent['providers'][0]['fields'][0];

		self::assertSame( 'object', $items['item_type'] );
		self::assertSame(
			array( array( 'item.name', 'string', false ), array( 'item.sku', 'string', true ), array( 'item.meta', 'array', false ) ),
			array_map( static fn ( array $field ): array => array( $field['id'], $field['type'], $field['nullable'] ), $items['item_schema'] )
		);
		self::assertSame( 'meta.key', $items['item_schema'][2]['item_schema'][0]['id'], 'Item fields are kept at every depth.' );
		self::assertStringNotContainsString( 'SECRET-SAMPLE', (string) wp_json_encode( $sent ), 'No sample value is sent.' );
		self::assertArrayNotHasKey( 'description', $items['item_schema'][0] );
	}

	public function test_a_stale_lock_or_a_missing_flow_is_refused_before_any_model_call(): void {
		$flow = self::create_flow( self::definition() );

		self::assertSame( 'webhook_craft_flow_conflict', self::code( self::propose( 'Rename', 'existing_draft', $flow['id'], $flow['lock_version'] + 1 ) ) );
		self::assertSame( 'webhook_craft_flow_not_found', self::code( self::propose( 'Rename', 'existing_draft', $flow['id'] + 99, 0 ) ) );
		self::assertSame( array(), self::$gateway->requests );
		self::assertSame( 0, self::rows() );
	}

	public function test_a_field_chain_is_placed_at_the_field_and_validated(): void {
		$flow          = self::create_flow( self::definition() );
		self::$gateway = new FakeModelGateway( array( array( 'reply' => FakeModelGateway::reply( '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}}]' ) ) ) );

		$proposal = self::data( self::propose( 'Trim and uppercase the title', 'field_chain', $flow['id'], $flow['lock_version'], '/payload/entries/2/value' ) );

		self::assertSame( '/payload/entries/2/value', $proposal['field']['path'] );
		self::assertSame( '[{"id":"text.trim","options":{}},{"id":"text.upper","options":{}}]', $proposal['field']['transforms_json'] );
		self::assertSame(
			array(
				array(
					'op'      => 'add',
					'pointer' => '/payload/entries/2/value/transforms',
				),
			),
			$proposal['diff']['operations']
		);
		self::assertSame( array(), $proposal['issues'] );
		self::assertStringContainsString( 'post.title', self::block( self::$gateway->requests[0]->prompt, 'field_node' ) );
		self::assertStringNotContainsString( '<flow_schema>', self::$gateway->requests[0]->prompt, 'A field chain needs no flow schema.' );

		foreach ( array( '/payload/entries/9/value', '/trigger', 'payload', '/payload/entries/0' ) as $path ) {
			self::assertSame( AiFailure::TARGET, self::code( self::propose( 'Trim', 'field_chain', $flow['id'], $flow['lock_version'], $path ) ), $path );
		}
	}

	public function test_a_malformed_reply_gets_one_corrective_retry(): void {
		self::$gateway = new FakeModelGateway(
			array(
				array( 'reply' => 'Sure! Here is the flow you asked for.' ),
				array( 'reply' => FakeModelGateway::reply( self::without_destination( self::definition() ) ) ),
			)
		);

		$retried = self::propose( 'Send new posts' );
		self::assertSame( 200, $retried->get_status() );
		self::assertSame( array( self::REMINDER ), self::data( $retried )['unresolved'], 'With no notes from the model, the reminder is still there.' );
		self::assertCount( 2, self::$gateway->requests );
		self::assertStringContainsString( '<correction>', self::$gateway->requests[1]->prompt );
		self::assertStringNotContainsString( 'Sure!', self::$gateway->requests[1]->prompt, 'The bad reply is not repeated.' );
		self::assertSame( '200', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT prompt_tokens FROM %i', self::wpdb()->prefix . Schema::AI_REQUESTS ) ), 'Tokens of both calls are counted.' );

		self::$gateway = new FakeModelGateway( array( array( 'reply' => '{}' ), array( 'reply' => '[]' ) ) );
		$response      = self::propose( 'Send new posts' );
		self::assertSame( 502, $response->get_status() );
		self::assertSame( AiFailure::OUTPUT, self::code( $response ) );
		self::assertCount( 2, self::$gateway->requests, 'Only one retry.' );
		self::assertSame( AiFailure::OUTPUT, (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT outcome FROM %i ORDER BY id DESC LIMIT 1', self::wpdb()->prefix . Schema::AI_REQUESTS ) ) );
	}

	public function test_provider_failures_become_their_own_errors(): void {
		foreach ( array(
			AiFailure::TIMEOUT  => 504,
			AiFailure::BLOCKED  => 503,
			AiFailure::PROVIDER => 502,
		) as $failure => $status ) {
			self::$gateway = new FakeModelGateway( array( array( 'failure' => $failure ) ) );
			$response      = self::propose( 'Send new posts' );

			self::assertSame( $status, $response->get_status(), $failure );
			self::assertSame( $failure, self::code( $response ) );
		}

		self::assertSame( array( AiFailure::TIMEOUT, AiFailure::BLOCKED, AiFailure::PROVIDER ), self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT outcome FROM %i ORDER BY id', self::wpdb()->prefix . Schema::AI_REQUESTS ) ) );
	}

	public function test_each_administrator_may_ask_ten_times_an_hour(): void {
		$first  = get_current_user_id();
		$reply  = array( 'reply' => FakeModelGateway::reply( self::without_destination( self::definition() ) ) );
		$script = array_fill( 0, AiRequests::LIMIT_PER_HOUR, $reply );

		self::$gateway = new FakeModelGateway( $script );
		for ( $i = 0; $i < AiRequests::LIMIT_PER_HOUR; $i++ ) {
			self::assertSame( 200, self::propose( 'Send new posts' )->get_status(), (string) $i );
		}

		$refused = self::propose( 'Send new posts' );
		self::assertSame( 429, $refused->get_status() );
		self::assertSame( AiFailure::QUOTA, self::code( $refused ) );
		self::assertSame( 429, self::propose( 'Send new posts' )->get_status(), 'Refused requests do not free a place.' );
		self::assertCount( AiRequests::LIMIT_PER_HOUR, self::$gateway->requests, 'A refused request calls no model.' );

		wp_set_current_user( self::user( 'administrator' ) );
		self::$gateway = new FakeModelGateway( array( $reply, $reply ) );
		self::assertSame( 200, self::propose( 'Send new posts' )->get_status(), 'The limit is per administrator.' );

		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET created_at = %s', self::wpdb()->prefix . Schema::AI_REQUESTS, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - 60 ) ) );
		wp_set_current_user( $first );
		self::assertSame( 200, self::propose( 'Send new posts' )->get_status(), 'Requests older than an hour no longer count.' );
		self::assertSame( 0, ( new AiRequests( self::wpdb(), new SystemClock() ) )->purge( 1, 100 ), 'Rows are kept until the retention period ends.' );
	}

	public function test_the_availability_matches_this_wordpress_and_never_contacts_a_provider(): void {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			self::assertSame( AiAvailability::UNSUPPORTED_WORDPRESS, AiAvailability::state(), 'Before WordPress 7.0 there is no AI Client.' );
			self::assertSame( array(), AiAvailability::providers() );

			return;
		}

		self::assertSame( AiAvailability::NO_PROVIDER, AiAvailability::state(), 'The test site has no provider key.' );

		add_filter( 'wp_supports_ai', '__return_false' );
		try {
			self::assertSame( AiAvailability::DISABLED_BY_SITE, AiAvailability::state() );
		} finally {
			remove_filter( 'wp_supports_ai', '__return_false' );
		}
	}

	public function test_the_wordpress_adapter_reports_a_blocked_prompt_without_a_request(): void {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			try {
				( new WpAiClientGateway() )->generate( ProposalPrompt::request( 'Send new posts', ProposalPrompt::NEW_FLOW, array(), null, null, null ) );
				self::fail( 'Before WordPress 7.0 the adapter refuses.' );
			} catch ( AiFailure $failure ) {
				self::assertSame( AiFailure::UNAVAILABLE, $failure->getMessage() );
			}

			return;
		}

		add_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		try {
			( new WpAiClientGateway() )->generate( ProposalPrompt::request( 'Send new posts', ProposalPrompt::NEW_FLOW, array(), null, null, null ) );
			self::fail( 'A prevented prompt is not sent.' );
		} catch ( AiFailure $failure ) {
			self::assertSame( AiFailure::BLOCKED, $failure->getMessage() );
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		}
	}

	public function test_the_wordpress_adapter_reads_a_reply_from_a_configured_provider_without_a_request(): void {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! class_exists( WP_Connector_Registry::class ) ) {
			self::markTestSkipped( 'The WordPress AI Client arrives in WordPress 7.0.' );
		}

		$connectors = WP_Connector_Registry::get_instance();
		self::assertNotNull( $connectors );
		$registry = AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( FakeAiProvider::ID ) ) {
			$registry->registerProvider( FakeAiProvider::class );
		}
		self::assertSame( array(), AiAvailability::providers(), 'A provider without a connector is not offered.' );

		$connectors->register(
			FakeAiProvider::ID,
			array(
				'name'           => 'Webhook Craft test provider',
				'type'           => 'ai_provider',
				'authentication' => array( 'method' => 'none' ),
			)
		);
		$requests = 0;
		$guard    = static function () use ( &$requests ) {
			++$requests;

			return new \WP_Error( 'webhook_craft_test_no_http', 'No HTTP request is allowed.' );
		};
		add_filter( 'pre_http_request', $guard );
		FakeAiModel::reset( '{"candidate_json":"{}","assumptions":[],"unresolved":[]}' );

		try {
			self::assertSame(
				array(
					array(
						'id'   => FakeAiProvider::ID,
						'name' => 'Webhook Craft test provider',
					),
				),
				AiAvailability::providers()
			);
			AiSettings::save( false );
			self::assertSame( AiAvailability::SWITCHED_OFF, AiAvailability::state() );
			AiSettings::save( true );
			self::assertSame( AiAvailability::READY, AiAvailability::state() );

			$request = ProposalPrompt::request( 'Send new posts', ProposalPrompt::NEW_FLOW, array(), null, null, null );
			$reply   = ( new WpAiClientGateway() )->generate( $request );

			self::assertSame( FakeAiModel::$reply, $reply->text );
			self::assertSame( FakeAiProvider::ID, $reply->provider_id );
			self::assertSame( 'Webhook Craft test provider', $reply->provider_name );
			self::assertSame( FakeAiDirectory::MODEL, $reply->model_id );
			self::assertSame( 120, $reply->prompt_tokens );
			self::assertSame( 30, $reply->completion_tokens );

			self::assertCount( 1, FakeAiModel::$calls );
			$config = FakeAiModel::$calls[0]['config'];
			self::assertSame( ProposalPrompt::MAX_TOKENS, $config->getMaxTokens() );
			self::assertSame( $request->system, $config->getSystemInstruction() );
			self::assertSame( 'application/json', $config->getOutputMimeType() );
			self::assertSame( $request->schema, $config->getOutputSchema() );
			self::assertSame( array(), (array) $config->getFunctionDeclarations(), 'No tools are offered to the model.' );
			$sent = '';
			foreach ( FakeAiModel::$calls[0]['prompt'] as $message ) {
				foreach ( $message->getParts() as $part ) {
					$sent .= (string) $part->getText();
				}
			}
			self::assertSame( $request->prompt, $sent );
			self::assertSame( 0, $requests, 'No HTTP request is made.' );
		} finally {
			remove_filter( 'pre_http_request', $guard );
			$connectors->unregister( FakeAiProvider::ID );
			AiSettings::save( false );
		}

		self::assertSame( array(), AiAvailability::providers(), 'Without its connector the provider is gone again.' );
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_ai_' . $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}

	/**
	 * Asks for a proposal.
	 *
	 * @param string      $text   Request text.
	 * @param string      $target Target.
	 * @param int|null    $flow   Flow ID.
	 * @param int|null    $lock   Lock version.
	 * @param string|null $path   Field node pointer.
	 */
	private static function propose( string $text, string $target = 'new_flow', ?int $flow = null, ?int $lock = null, ?string $path = null ): WP_REST_Response {
		$params = array(
			'text'         => $text,
			'target'       => $target,
			'flow_id'      => $flow,
			'lock_version' => $lock,
			'path'         => $path,
		);

		return self::call( 'POST', '/ai/proposals', array_filter( $params, static fn ( $value ): bool => null !== $value ) );
	}

	/**
	 * Creates a flow with a draft and returns its detail.
	 *
	 * @param string $definition Definition JSON.
	 * @return array{id: int, lock_version: int}
	 */
	private static function create_flow( string $definition ): array {
		$created = self::data( self::call( 'POST', '/flows', array( 'name' => 'Content index' ) ) );
		$saved   = self::data(
			self::call(
				'PATCH',
				'/flows/' . $created['id'],
				array(
					'lock_version' => $created['lock_version'],
					'definition'   => $definition,
				)
			)
		);

		return array(
			'id'           => (int) $saved['id'],
			'lock_version' => (int) $saved['lock_version'],
		);
	}

	/**
	 * The post-published example definition.
	 */
	private static function definition(): string {
		$definition = PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' );
		self::assertStringContainsString( self::DESTINATION, $definition );

		return $definition;
	}

	/**
	 * A definition without its destination, as compact JSON.
	 *
	 * @param string $definition Definition JSON.
	 */
	private static function without_destination( string $definition ): string {
		$data = json_decode( $definition );
		self::assertInstanceOf( \stdClass::class, $data );
		unset( $data->destination );

		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
	}

	/**
	 * One tagged block of a prompt.
	 *
	 * @param string $prompt Prompt.
	 * @param string $name   Block name.
	 */
	private static function block( string $prompt, string $name ): string {
		self::assertSame( 1, preg_match( '~<' . $name . '>\n(.*?)\n</' . $name . '>~s', $prompt, $match ), $name );

		return $match[1];
	}

	/**
	 * AI request rows.
	 */
	private static function rows(): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::AI_REQUESTS ) );
	}

	/**
	 * Calls a route.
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
}
