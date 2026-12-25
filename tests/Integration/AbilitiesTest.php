<?php
/**
 * Integration tests for the agent tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Maintenance\AgentPurgeJob;
use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AiRequests;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilitiesAdapter;
use WPVibes\WebhookCraft\Integrations\Abilities\AbilityRunner;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingScheduler;

/**
 * Checkpoint 6A (docs/PHASE_6_PLAN.md; ADR-0029) on WordPress with the Abilities API (6.9 and
 * later): registration only while the switch is on, permissions and the error codes of each
 * channel, no network, no writes and no personal data, the quota and the audit.
 *
 * The tools are registered by a test adapter whose services use a synthetic master key, inside
 * the core registration hooks. No test sends a request: WordPress HTTP is short-circuited and
 * must stay unused.
 */
#[Group( 'abilities' )]
final class AbilitiesTest extends IntegrationTestCase {

	private const TOOLS = array(
		'webhook-craft/list-triggers',
		'webhook-craft/list-providers',
		'webhook-craft/get-field-schema',
		'webhook-craft/list-transformers',
		'webhook-craft/get-transformer-schema',
		'webhook-craft/validate-flow',
		'webhook-craft/transform-data',
		'webhook-craft/preview-payload',
	);

	/**
	 * Requests WordPress HTTP was asked to make.
	 *
	 * @var int
	 */
	private int $http_calls = 0;

	/**
	 * The clock of the test's quota and audit.
	 *
	 * @var FixedClock
	 */
	private FixedClock $clock;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		delete_option( AgentSettings::OPTION );
		self::unregister();
		$this->clock = new FixedClock( '2026-12-22T10:15:20Z' );
		add_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		self::unregister();
		delete_option( AgentSettings::OPTION );
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http_calls, 'No request is ever sent.' );
		parent::tearDown();
	}

	/**
	 * Counts and refuses any HTTP request.
	 */
	public function no_http(): WP_Error {
		++$this->http_calls;

		return new WP_Error( 'webhook_craft_test_no_http', 'No HTTP in tests.' );
	}

	public function test_nothing_is_registered_while_every_switch_is_off(): void {
		self::assertTrue( AgentSettings::api_available() );
		$this->register();

		self::assertSame( array(), self::ours() );
		self::assertFalse( wp_has_ability_category( AbilitiesAdapter::CATEGORY ) );
	}

	public function test_the_discovery_tools_are_registered_with_schemas_and_read_only_annotations(): void {
		$this->register( true );

		self::assertSame( self::TOOLS, self::ours() );
		self::assertTrue( wp_has_ability_category( AbilitiesAdapter::CATEGORY ) );
		foreach ( self::TOOLS as $name ) {
			$ability = wp_get_ability( $name );
			self::assertNotNull( $ability, $name );
			self::assertSame( 'object', $ability->get_input_schema()['type'] ?? null, $name );
			self::assertSame( 'object', $ability->get_output_schema()['type'] ?? null, $name );
			self::assertSame( AbilitiesAdapter::CATEGORY, $ability->get_category(), $name );
			$meta = $ability->get_meta();
			self::assertTrue( $meta['show_in_rest'] ?? null, $name );
			self::assertSame( array( 'public' => false ), $meta['mcp'] ?? null, $name . ': not offered to MCP while its switch is off.' );
			self::assertNotTrue( $meta['public'] ?? null, $name . ': never public.' );
			self::assertTrue( $meta['annotations']['readonly'] ?? null, $name );
			self::assertFalse( $meta['annotations']['destructive'] ?? null, $name );
		}
	}

	public function test_each_tool_answers_without_network_writes_or_personal_data(): void {
		$this->register( true );
		$before = self::counts();

		$answers = array(
			'list-triggers'          => self::tool( 'list-triggers' ),
			'list-providers'         => self::tool( 'list-providers', array( 'trigger' => 'wp.post.published' ) ),
			'get-field-schema'       => self::tool( 'get-field-schema', array( 'trigger' => 'wp.post.published' ) ),
			'list-transformers'      => self::tool( 'list-transformers', array( 'type' => 'string' ) ),
			'get-transformer-schema' => self::tool( 'get-transformer-schema', array( 'id' => 'text.trim' ) ),
			'validate-flow'          => self::tool( 'validate-flow', array( 'definition_json' => self::flow( '{"kind":"field","ref":"post.title"}' ) ) ),
			'transform-data'         => self::tool(
				'transform-data',
				array(
					'value_json'      => '"  Jane  "',
					'transforms_json' => '[{"id":"text.trim","options":{}}]',
				)
			),
			'preview-payload'        => self::tool(
				'preview-payload',
				array(
					'definition_json' => self::flow( '{"kind":"field","ref":"post.title"}' ),
					'sample'          => 'synthetic.post.basic',
				)
			),
		);

		foreach ( $answers as $tool => $answer ) {
			self::assertIsArray( $answer, $tool );
			$json = (string) wp_json_encode( $answer );
			self::assertStringNotContainsString( '://', $json, $tool . ': no URL.' );
			self::assertDoesNotMatchRegularExpression( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $json, $tool . ': no email.' );
			self::assertStringNotContainsString( 'example.com', $json, $tool . ': not even the host.' );
		}

		self::assertContains( 'wp.post.published', array_column( $answers['list-triggers']['triggers'], 'id' ) );
		self::assertContains( 'post', array_column( $answers['list-providers']['providers'], 'id' ) );
		self::assertContains( 'post.title', array_column( $answers['get-field-schema']['fields'], 'id' ) );
		self::assertContains( 'text.trim', array_column( $answers['list-transformers']['transformers'], 'id' ) );
		self::assertSame( 'text.trim', $answers['get-transformer-schema']['transformer']['id'] );
		self::assertSame(
			array(
				'valid'  => true,
				'errors' => array(),
			),
			$answers['validate-flow']
		);
		self::assertSame( '"Jane"', $answers['transform-data']['output_json'] );
		self::assertFalse( $answers['transform-data']['output_missing'] );
		self::assertTrue( $answers['preview-payload']['valid'] );
		self::assertSame( array( 'method', 'header_names', 'content_type', 'authentication', 'timeout' ), array_keys( $answers['preview-payload']['request'] ), 'No URL and no body.' );

		self::assertSame( $before, self::counts(), 'No flow, revision, credential or delivery was written.' );
	}

	public function test_a_personal_payload_is_withheld_even_from_a_synthetic_sample(): void {
		$this->register( true );

		$personal = self::tool(
			'preview-payload',
			array(
				'definition_json' => self::flow( '{"kind":"field","ref":"post.author_id"}' ),
				'sample'          => 'synthetic.post.basic',
			)
		);
		self::assertIsArray( $personal );
		self::assertTrue( $personal['redacted'] );
		self::assertNull( $personal['payload_json'] );

		$standard = self::tool(
			'preview-payload',
			array(
				'definition_json' => self::flow( '{"kind":"field","ref":"post.title"}' ),
				'sample'          => 'synthetic.post.basic',
			)
		);
		self::assertIsArray( $standard );
		self::assertFalse( $standard['redacted'] );
		self::assertIsString( $standard['payload_json'] );
	}

	public function test_a_preview_refuses_anything_but_a_synthetic_sample(): void {
		$this->register( true );
		$post = self::factory_post();

		foreach ( array( 'post:' . $post, (string) $post, 'synthetic.post.unknown' ) as $sample ) {
			$answer = self::tool(
				'preview-payload',
				array(
					'definition_json' => self::flow( '{"kind":"field","ref":"post.title"}' ),
					'sample'          => $sample,
				)
			);
			self::assertInstanceOf( WP_Error::class, $answer, $sample );
			self::assertSame( 'webhook_craft_agent_synthetic_only', $answer->get_error_code(), $sample );
		}
	}

	public function test_transform_data_keeps_exact_numbers_and_reports_errors_relative_to_its_input(): void {
		$this->register( true );

		$unknown = self::tool(
			'transform-data',
			array(
				'value_json'      => '"x"',
				'transforms_json' => '[{"id":"text.trim","options":{}},{"id":"text.nonexistent","options":{}}]',
			)
		);
		self::assertIsArray( $unknown );
		self::assertFalse( $unknown['valid'] );
		self::assertNull( $unknown['output_json'] );
		self::assertSame( '/transforms/1/id', $unknown['errors'][0]['pointer'] ?? null );

		$not_a_list = self::tool(
			'transform-data',
			array(
				'value_json'      => '"x"',
				'transforms_json' => '{"id":"text.trim"}',
			)
		);
		self::assertIsArray( $not_a_list );
		self::assertSame( 'webhook_craft_invalid_type', $not_a_list['errors'][0]['code'] ?? null );

		$injected = self::tool(
			'transform-data',
			array(
				'value_json'      => '"x"}],"x":[{',
				'transforms_json' => '[]',
			)
		);
		self::assertInstanceOf( WP_Error::class, $injected, 'Text that is not one JSON value never reaches the flow.' );
		self::assertSame( 'webhook_craft_definition_unreadable', $injected->get_error_code() );

		$fraction = self::tool(
			'transform-data',
			array(
				'value_json'      => '12.50',
				'transforms_json' => '[]',
			)
		);
		self::assertInstanceOf( WP_Error::class, $fraction, 'Configuration numbers are whole; decimals are strings.' );
		self::assertSame( 'webhook_craft_definition_unreadable', $fraction->get_error_code() );

		foreach ( array( '"12.50"', '9007199254740991', '-9007199254740991', '{}', '[]', 'null', 'false', '0' ) as $value ) {
			$exact = self::tool(
				'transform-data',
				array(
					'value_json'      => $value,
					'transforms_json' => '[]',
				)
			);
			self::assertIsArray( $exact, $value );
			self::assertSame( $value, $exact['output_json'], $value . ' is returned exactly, type included.' );
			self::assertFalse( $exact['output_missing'], $value );
			self::assertFalse( $exact['output_withheld'], $value );
		}
	}

	public function test_transform_data_withholds_any_output_that_holds_a_url_or_an_email(): void {
		$this->register( true );

		$withheld = array(
			'email'        => array( '"jane@shop.test"', '[]' ),
			'url'          => array( '"https://shop.test/a"', '[{"id":"text.trim","options":{}}]' ),
			'nested email' => array( '{"contact":{"email":"jane@shop.test"}}', '[]' ),
			'nested url'   => array( '["a","https://shop.test/"]', '[]' ),
			'built email'  => array( '"jane at shop.test"', '[{"id":"text.replace","options":{"search":" at ","replace":"@"}}]' ),
			'built url'    => array( '"https:||shop.test"', '[{"id":"text.replace","options":{"search":"||","replace":"//"}}]' ),
		);
		foreach ( $withheld as $case => list( $value, $transforms ) ) {
			$input   = array(
				'value_json'      => $value,
				'transforms_json' => $transforms,
			);
			$answers = array(
				'direct' => self::tool( 'transform-data', $input ),
				'rest'   => self::rest( 'transform-data', $input )->get_data(),
			);
			foreach ( $answers as $channel => $answer ) {
				$label = $case . ' (' . $channel . ')';
				self::assertIsArray( $answer, $label );
				self::assertTrue( $answer['valid'], $label );
				self::assertNull( $answer['output_json'], $label );
				self::assertTrue( $answer['output_withheld'], $label );
				self::assertFalse( $answer['output_missing'], $label . ': withheld is not missing.' );
				$json = str_replace( '\\/', '/', (string) wp_json_encode( $answer ) );
				self::assertStringNotContainsString( 'shop.test', $json, $label . ': nowhere in the answer.' );
			}
		}

		$plain = self::tool(
			'transform-data',
			array(
				'value_json'      => '"  jane at shop  "',
				'transforms_json' => '[{"id":"text.trim","options":{}}]',
			)
		);
		self::assertIsArray( $plain );
		self::assertSame( '"jane at shop"', $plain['output_json'] );
		self::assertFalse( $plain['output_withheld'] );
	}

	public function test_refusals_return_each_channels_code_write_one_row_each_and_use_no_quota(): void {
		$this->register( true );
		$editor = self::user( 'editor' );

		// Direct execute(): core's code.
		wp_set_current_user( $editor );
		$first  = wp_get_ability( 'webhook-craft/list-triggers' )?->execute( array() );
		$second = wp_get_ability( 'webhook-craft/list-triggers' )?->execute( array() );
		self::assertInstanceOf( WP_Error::class, $first );
		self::assertSame( 'ability_invalid_permissions', $first->get_error_code() );
		self::assertInstanceOf( WP_Error::class, $second );
		self::assertSame(
			array( 'webhook_craft_agent_not_authorized', 'webhook_craft_agent_not_authorized' ),
			self::outcomes(),
			'Two refused calls in one request write two rows.'
		);

		// The REST route: its own code.
		$response = self::rest( 'list-triggers' );
		self::assertSame( 'rest_ability_cannot_execute', self::code( $response ) );
		self::assertContains( $response->get_status(), array( 401, 403 ) );
		self::assertCount( 3, self::outcomes() );

		// Logged out.
		wp_set_current_user( 0 );
		self::assertSame( 'rest_ability_cannot_execute', self::code( self::rest( 'list-triggers' ) ) );
		self::assertSame( 'webhook_craft_agent_login_required', self::outcomes()[3] ?? null );

		// The switch turned off after registration.
		wp_set_current_user( self::user( 'administrator' ) );
		AgentSettings::save( array( AgentSettings::DISCOVERY => false ) );
		$off = wp_get_ability( 'webhook-craft/list-triggers' )?->execute( array() );
		self::assertInstanceOf( WP_Error::class, $off );
		self::assertSame( 'ability_invalid_permissions', $off->get_error_code() );
		self::assertSame( 'webhook_craft_agent_disabled', self::outcomes()[4] ?? null );

		self::assertSame( 0, self::rows( Schema::AGENT_QUOTA ), 'A refused call uses no quota.' );
	}

	public function test_input_that_breaks_the_schema_is_refused_before_plugin_code_and_not_audited(): void {
		$this->register( true );

		$direct = wp_get_ability( 'webhook-craft/list-providers' )?->execute( array( 'trigger' => 7 ) );
		self::assertInstanceOf( WP_Error::class, $direct );
		self::assertSame( 'ability_invalid_input', $direct->get_error_code() );

		$extra = wp_get_ability( 'webhook-craft/list-triggers' )?->execute( array( 'unexpected' => 'x' ) );
		self::assertInstanceOf( WP_Error::class, $extra );
		self::assertSame( 'ability_invalid_input', $extra->get_error_code() );

		$response = self::rest( 'list-providers', array() );
		self::assertSame( 'ability_invalid_input', self::code( $response ) );
		self::assertSame( 400, $response->get_status() );

		self::assertSame( array(), self::outcomes(), 'No plugin code ran, so nothing is audited.' );
		self::assertSame( 0, self::rows( Schema::AGENT_QUOTA ) );
	}

	public function test_an_engine_refusal_is_the_plugins_code_and_is_audited_once(): void {
		$this->register( true );

		$answer = self::tool( 'list-providers', array( 'trigger' => 'wc.order.paid' ) );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 'webhook_craft_trigger_unavailable', $answer->get_error_code() );

		$response = self::rest( 'get-field-schema', array( 'trigger' => 'nope.nothing' ) );
		self::assertSame( 'webhook_craft_trigger_unavailable', self::code( $response ) );
		self::assertSame( 404, $response->get_status() );

		self::assertSame( array( 'webhook_craft_trigger_unavailable', 'webhook_craft_trigger_unavailable' ), self::outcomes() );
	}

	public function test_sixty_calls_a_minute_succeed_through_rest_and_directly_and_the_sixty_first_is_refused(): void {
		$this->register( true );

		for ( $call = 1; $call <= 30; ++$call ) {
			self::assertSame( 200, self::rest( 'list-triggers' )->get_status(), 'REST call ' . $call );
			self::assertIsArray( self::tool( 'list-triggers' ), 'Direct call ' . $call );
		}

		$response = self::rest( 'list-triggers' );
		self::assertSame( 'webhook_craft_agent_rate_limited', self::code( $response ) );
		self::assertSame( 429, $response->get_status() );
		$direct = self::tool( 'list-triggers' );
		self::assertInstanceOf( WP_Error::class, $direct );
		self::assertSame( 'webhook_craft_agent_rate_limited', $direct->get_error_code() );

		$outcomes = self::outcomes();
		self::assertCount( 62, $outcomes, 'Exactly one row per call.' );
		self::assertSame( 60, count( array_keys( $outcomes, AgentRecords::OK, true ) ) );
		self::assertSame( 2, count( array_keys( $outcomes, 'webhook_craft_agent_rate_limited', true ) ) );

		// The next minute allows calls again.
		$this->clock = new FixedClock( '2026-12-22T10:16:00Z' );
		self::unregister();
		$this->register( true );
		self::assertIsArray( self::tool( 'list-triggers' ) );
	}

	public function test_the_quota_counts_every_call_over_separate_connections_and_survives_a_cache_flush(): void {
		$first  = new AgentRecords( $this->connection(), $this->clock );
		$second = new AgentRecords( $this->connection(), $this->clock );
		$user   = get_current_user_id();

		$numbers = array();
		for ( $call = 0; $call < 6; ++$call ) {
			$numbers[] = ( 0 === $call % 2 ? $first : $second )->charge( $user );
			if ( 3 === $call ) {
				wp_cache_flush();
			}
		}

		self::assertSame( array( 1, 2, 3, 4, 5, 6 ), $numbers, 'No call is lost and the count is not reset.' );
		self::assertSame( '6', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT calls FROM %i WHERE user_id = %d', self::wpdb()->prefix . Schema::AGENT_QUOTA, $user ) ) );
	}

	public function test_a_quota_or_audit_that_cannot_be_written_fails_closed(): void {
		AgentSettings::save( array( AgentSettings::DISCOVERY => true ) );

		$quota_down = new AbilityRunner( static fn () => Plugin::rest_services( self::vault() ), new AgentRecords( $this->connection( array( '/INSERT INTO `?\w*' . Schema::AGENT_QUOTA . '/' ) ), $this->clock ) );
		$answer     = $quota_down->execute( AbilitiesAdapter::abilities()[0], array() );
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( 'webhook_craft_agent_quota_unavailable', $answer->get_error_code() );

		$audit_down = new AbilityRunner( static fn () => Plugin::rest_services( self::vault() ), new AgentRecords( $this->connection( array( '/INSERT INTO `?\w*' . Schema::AGENT_AUDIT . '/' ) ), $this->clock ) );
		$answer     = $audit_down->execute( AbilitiesAdapter::abilities()[0], array() );
		self::assertInstanceOf( WP_Error::class, $answer, 'A result is withheld when its call cannot be audited.' );
		self::assertSame( 'webhook_craft_agent_audit_failed', $answer->get_error_code() );
	}

	public function test_old_audit_rows_and_past_quota_minutes_are_purged(): void {
		$records = new AgentRecords( self::wpdb(), $this->clock );
		$table   = self::wpdb()->prefix . Schema::AGENT_AUDIT;
		foreach ( array( '2026-11-01 00:00:00', '2026-12-22 10:00:00' ) as $time ) {
			self::wpdb()->insert(
				$table,
				array(
					'user_id'    => 1,
					'ability'    => 'webhook-craft/list-triggers',
					'outcome'    => 'ok',
					'created_at' => $time,
				)
			);
		}
		foreach ( array( '2026-12-22 10:00:00', '2026-12-22 10:15:00' ) as $minute ) {
			self::wpdb()->insert(
				self::wpdb()->prefix . Schema::AGENT_QUOTA,
				array(
					'user_id'      => 1,
					'window_start' => $minute,
					'calls'        => 3,
				)
			);
		}

		self::assertSame(
			array(
				'audit' => 1,
				'quota' => 1,
			),
			$records->purge( 30, 200 )
		);
		self::assertSame( array( '2026-12-22 10:00:00' ), self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT created_at FROM %i', $table ) ) );
		self::assertSame( array( '2026-12-22 10:15:00' ), self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT window_start FROM %i', self::wpdb()->prefix . Schema::AGENT_QUOTA ) ) );
		self::assertSame(
			array(
				'calls'   => 1,
				'refused' => 0,
			),
			$records->last_day()
		);
	}

	public function test_an_agent_preview_reads_nothing_from_the_site_and_answers_without_urls(): void {
		$this->register( true );
		// Live values a preview must never read: any read would put these markers in the answer.
		$live_url  = static fn (): string => 'https://live-probe.test/';
		$live_name = static fn (): string => 'Live Probe Name';
		add_filter( 'home_url', $live_url );
		add_filter( 'pre_option_blogname', $live_name );

		$cases = array(
			'site.name'      => '{"kind":"field","ref":"site.name"}',
			'site.url'       => '{"kind":"field","ref":"site.url"}',
			'post.permalink' => '{"kind":"field","ref":"post.permalink"}',
			'mixed'          => '{"kind":"object","entries":[{"key":"author","value":{"kind":"field","ref":"post.author_id"}},{"key":"site","value":{"kind":"field","ref":"site.name"}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]}',
		);
		try {
			foreach ( $cases as $case => $node ) {
				$input   = array(
					'definition_json' => self::flow( $node ),
					'sample'          => 'synthetic.post.basic',
				);
				$answers = array(
					'direct' => self::tool( 'preview-payload', $input ),
					'rest'   => self::rest( 'preview-payload', $input )->get_data(),
				);
				foreach ( $answers as $channel => $answer ) {
					$label = $case . ' (' . $channel . ')';
					self::assertIsArray( $answer, $label );
					self::assertTrue( $answer['valid'], $label );
					$json = (string) wp_json_encode( $answer );
					self::assertStringNotContainsString( 'live-probe', $json, $label . ': the site address is not read.' );
					self::assertStringNotContainsString( 'Live Probe Name', $json, $label . ': the site name is not read.' );
					self::assertStringNotContainsString( '://', str_replace( '\\/', '/', $json ), $label . ': no URL anywhere in the answer.' );
					self::assertStringNotContainsString( 'example.com', $json, $label . ': not even a synthetic host.' );

					if ( 'site.name' === $case ) {
						self::assertFalse( $answer['redacted'], $label );
						self::assertSame( '{"value":"Example Site"}', $answer['payload_json'], $label . ': the synthetic site name.' );
					} else {
						self::assertTrue( $answer['redacted'], $label );
						self::assertNull( $answer['payload_json'], $label );
					}
				}
			}
		} finally {
			remove_filter( 'home_url', $live_url );
			remove_filter( 'pre_option_blogname', $live_name );
		}
	}

	public function test_the_admin_preview_still_reads_the_site(): void {
		$name = static fn (): string => 'Live Probe Name';
		add_filter( 'pre_option_blogname', $name );
		try {
			$services = Plugin::rest_services( self::vault() );
			$preview  = $services->preview->run(
				\WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder::for_configuration()->decode( self::flow( '{"kind":"field","ref":"site.name"}' ) ),
				\WPVibes\WebhookCraft\Domain\Event\SampleReference::fixture( 'synthetic.post.basic' ),
				false
			);
		} finally {
			remove_filter( 'pre_option_blogname', $name );
		}

		self::assertSame( '{"value":"Live Probe Name"}', $preview['payload_json'], 'Only the agent tools are isolated.' );
	}

	public function test_expired_audit_rows_drain_in_bounded_passes_that_continue_while_full(): void {
		$per_pass = AgentPurgeJob::BATCHES * RetentionJob::BATCH;
		self::audit_rows( $per_pass * 2 + 150, '2026-10-01 00:00:00' );
		self::audit_rows( 40, '2026-12-22 10:00:00' );
		$scheduler = new RecordingScheduler();
		$job       = new AgentPurgeJob( new AgentRecords( self::wpdb(), $this->clock ), new AiRequests( self::wpdb(), $this->clock ), $scheduler, new DispatchHealth() );

		self::assertSame(
			array(
				'deleted'   => $per_pass,
				'continued' => true,
			),
			$job->run(),
			'A pass stops after its batches and asks for a continuation.'
		);
		self::assertSame( array( AgentPurgeJob::HOOK => 1 ), $scheduler->soon );

		// New calls keep arriving between passes.
		self::audit_rows( 300, '2026-12-22 10:15:00' );
		self::assertSame(
			array(
				'deleted'   => $per_pass,
				'continued' => true,
			),
			$job->run()
		);
		self::assertSame(
			array(
				'deleted'   => 150,
				'continued' => false,
			),
			$job->run(),
			'The last expired rows go and no continuation is asked for.'
		);
		self::assertSame( array( AgentPurgeJob::HOOK => 2 ), $scheduler->soon );
		self::assertSame( 340, self::rows( Schema::AGENT_AUDIT ), 'Every row inside the retention period is kept.' );
		self::assertSame( '0', (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at < %s', self::wpdb()->prefix . Schema::AGENT_AUDIT, '2026-11-22 10:15:20' ) ) );
	}

	public function test_the_purge_also_deletes_ai_requests_past_the_retention_period(): void {
		foreach ( array( '2026-10-01 00:00:00', '2026-10-02 00:00:00', '2026-12-22 09:00:00' ) as $time ) {
			self::wpdb()->insert(
				self::wpdb()->prefix . Schema::AI_REQUESTS,
				array(
					'user_id'           => 1,
					'target'            => 'new_flow',
					'outcome'           => 'ok',
					'provider'          => 'fake',
					'model'             => 'fake-model-1',
					'prompt_tokens'     => 100,
					'completion_tokens' => 50,
					'created_at'        => $time,
				)
			);
		}

		$job = new AgentPurgeJob( new AgentRecords( self::wpdb(), $this->clock ), new AiRequests( self::wpdb(), $this->clock ), new RecordingScheduler(), new DispatchHealth() );

		self::assertSame(
			array(
				'deleted'   => 2,
				'continued' => false,
			),
			$job->run()
		);
		self::assertSame( 1, self::rows( Schema::AI_REQUESTS ), 'A request inside the retention period is kept.' );
	}

	public function test_a_purge_whose_continuation_cannot_be_scheduled_is_reported(): void {
		self::audit_rows( AgentPurgeJob::BATCHES * RetentionJob::BATCH + 1, '2026-10-01 00:00:00' );
		delete_option( DispatchHealth::OPTION );
		$job = new AgentPurgeJob( new AgentRecords( self::wpdb(), $this->clock ), new AiRequests( self::wpdb(), $this->clock ), new RecordingScheduler( false ), new DispatchHealth() );

		self::assertTrue( $job->run()['continued'] );
		self::assertStringContainsString( 'webhook_craft_schedule_failed', (string) wp_json_encode( get_option( DispatchHealth::OPTION ) ) );
		delete_option( DispatchHealth::OPTION );
	}

	/**
	 * Registers the tools of a test adapter as a new request would: the core registries are
	 * rebuilt, so core fires its registration hooks again and every plugin registers afresh.
	 * The test adapter runs first, so the plugin's own adapter finds its tools registered and
	 * adds nothing.
	 *
	 * @param bool $on Whether the discovery switch is on.
	 */
	private function register( bool $on = false ): void {
		AgentSettings::save( array( AgentSettings::DISCOVERY => $on ) );

		$vault    = self::vault();
		$adapter  = new AbilitiesAdapter( new AbilityRunner( static fn () => Plugin::rest_services( $vault ), new AgentRecords( self::wpdb(), $this->clock ) ) );
		$category = array( $adapter, 'register_category' );
		$tools    = array( $adapter, 'register_abilities' );
		add_action( 'wp_abilities_api_categories_init', $category, 0, 0 );
		add_action( 'wp_abilities_api_init', $tools, 0, 0 );
		try {
			self::rebuild_registries();
		} finally {
			remove_action( 'wp_abilities_api_categories_init', $category, 0 );
			remove_action( 'wp_abilities_api_init', $tools, 0 );
		}
	}

	/**
	 * Drops the core ability and category registries and builds them again.
	 */
	private static function rebuild_registries(): void {
		foreach ( array( \WP_Abilities_Registry::class, \WP_Ability_Categories_Registry::class ) as $registry ) {
			( new \ReflectionProperty( $registry, 'instance' ) )->setValue( null, null );
		}
		wp_get_abilities();
	}

	/**
	 * Removes the plugin's tools and category, whoever registered them.
	 */
	private static function unregister(): void {
		delete_option( AgentSettings::OPTION );
		self::rebuild_registries();
	}

	/**
	 * Names of the registered `webhook-craft/` abilities, in registration order.
	 *
	 * @return list<string>
	 */
	private static function ours(): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), AbilitiesAdapter::NAMESPACE . '/' ) ) {
				$names[] = $ability->get_name();
			}
		}

		return $names;
	}

	/**
	 * Runs a tool directly.
	 *
	 * @param string               $tool  Tool name.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function tool( string $tool, array $input = array() ): mixed {
		$ability = wp_get_ability( AbilitiesAdapter::NAMESPACE . '/' . $tool );
		self::assertNotNull( $ability, $tool );

		return $ability->execute( $input );
	}

	/**
	 * Runs a tool through the REST route, as a read-only tool is run: GET with the input in the
	 * query.
	 *
	 * @param string               $tool  Tool name.
	 * @param array<string, mixed> $input Input.
	 */
	private static function rest( string $tool, array $input = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . AbilitiesAdapter::NAMESPACE . '/' . $tool . '/run' );
		if ( array() !== $input ) {
			$request->set_query_params( array( 'input' => $input ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * The response's error code.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private static function code( WP_REST_Response $response ): string {
		$data = $response->get_data();

		return is_array( $data ) && is_string( $data['code'] ?? null ) ? $data['code'] : '';
	}

	/**
	 * Audit outcomes, oldest first.
	 *
	 * @return list<string>
	 */
	private static function outcomes(): array {
		return array_values( array_map( 'strval', self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT outcome FROM %i ORDER BY id', self::wpdb()->prefix . Schema::AGENT_AUDIT ) ) ) );
	}

	/**
	 * Rows in a plugin table.
	 *
	 * @param string $table Table constant.
	 */
	private static function rows( string $table ): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . $table ) );
	}

	/**
	 * Rows in the tables a tool must never write.
	 *
	 * @return array<string, int>
	 */
	private static function counts(): array {
		$counts = array();
		foreach ( array( Schema::FLOWS, Schema::REVISIONS, Schema::CREDENTIALS, Schema::DELIVERIES, Schema::ATTEMPTS ) as $table ) {
			$counts[ $table ] = self::rows( $table );
		}

		return $counts;
	}

	/**
	 * Audit rows at one time, written in bulk.
	 *
	 * @param int    $count How many.
	 * @param string $time  UTC time, as stored.
	 */
	private static function audit_rows( int $count, string $time ): void {
		while ( $count > 0 ) {
			$chunk  = min( 200, $count );
			$count -= $chunk;
			$values = array();
			for ( $i = 0; $i < $chunk; $i++ ) {
				array_push( $values, 1, 'webhook-craft/list-triggers', 'ok', $time );
			}
			self::wpdb()->query( (string) self::wpdb()->prepare( 'INSERT INTO %i (user_id, ability, outcome, created_at) VALUES ' . implode( ', ', array_fill( 0, $chunk, '(%d, %s, %s, %s)' ) ), self::wpdb()->prefix . Schema::AGENT_AUDIT, ...$values ) );
		}
	}

	/**
	 * A post-published flow with one payload entry, as JSON text.
	 *
	 * @param string $node The entry's node.
	 */
	private static function flow( string $node ): string {
		return '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,'
			. '"payload":{"kind":"object","entries":[{"key":"value","value":' . $node . '}]},'
			. '"destination":{"url":"https://example.com/hook","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},'
			. '"delivery":{"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}}';
	}

	/**
	 * A real post, whose ID must not be accepted as a sample.
	 */
	private static function factory_post(): int {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Agent preview probe',
				'post_status' => 'draft',
			)
		);
		self::assertIsInt( $id );

		return $id;
	}

	/**
	 * A new user with a role.
	 *
	 * @param string $role Role.
	 */
	private static function user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_agent_' . $role . '_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}
}
