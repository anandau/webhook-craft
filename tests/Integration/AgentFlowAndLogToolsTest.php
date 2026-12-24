<?php
/**
 * Integration tests for the agent read, draft and log tools.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use WP_Error;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliverySource;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * Checkpoint 6B (docs/PHASE_6_PLAN.md; ADR-0030) on WordPress with the Abilities API: each
 * group only behind its own switch; flows read without their destination and with URL and
 * email text withheld (D85); drafts that never touch the destination, the published revision
 * or the enabled state; delivery logs with codes only; and the audit target of each call.
 */
#[Group( 'abilities' )]
final class AgentFlowAndLogToolsTest extends IntegrationTestCase {

	use AbilityHarness;

	private const READ = array( 'webhook-craft/list-flows', 'webhook-craft/get-flow' );

	private const DRAFTS = array( 'webhook-craft/create-draft-flow', 'webhook-craft/update-draft-flow' );

	private const LOGS = array( 'webhook-craft/get-delivery-logs', 'webhook-craft/diagnose-delivery' );

	/**
	 * The payload of the test flow: typed text, a money string, a URL and an email literal,
	 * exact empty containers, null, zero and false.
	 */
	private const PAYLOAD = '{"kind":"object","entries":[{"key":"source","value":{"kind":"literal","value":"my-shop"}},{"key":"api_key","value":{"kind":"literal","value":"sk_live_123"}},{"key":"image","value":{"kind":"literal","value":"https://cdn.shop.test/x.png"}},{"key":"contact","value":{"kind":"literal","value":"ops@shop.test"}},{"key":"price","value":{"kind":"literal","value":"12.50"}},{"key":"extras","value":{"kind":"literal","value":{"empty_object":{},"empty_list":[],"none":null,"zero":0,"off":false}}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]}';

	/**
	 * What an agent sees of that payload.
	 */
	private const PAYLOAD_SEEN = '{"kind":"object","entries":[{"key":"source","value":{"kind":"literal","value":"my-shop"}},{"key":"api_key","value":{"kind":"literal","value":"sk_live_123"}},{"key":"image","value":{"kind":"literal","value":"[withheld]"}},{"key":"contact","value":{"kind":"literal","value":"[withheld]"}},{"key":"price","value":{"kind":"literal","value":"12.50"}},{"key":"extras","value":{"kind":"literal","value":{"empty_object":{},"empty_list":[],"none":null,"zero":0,"off":false}}},{"key":"title","value":{"kind":"field","ref":"post.title"}}]}';

	private const DESTINATION = '{"url":"https://receiver.shop.test/hook?key=s3cret-query","method":"POST","body_format":"json","headers":[{"name":"X-Secret","value":"hdr-s3cret"}],"query":[],"authentication":{"type":"bearer","credential":"cred-alias-7"},"timeout_seconds":15}';

	private const DELIVERY = '{"max_attempts":5,"retry_mode":"safe_only","missing_value_policy":"error"}';

	/**
	 * Values that must never reach an agent.
	 */
	private const SECRETS = array( 'receiver.shop.test', 's3cret', 'hdr-s3cret', 'cred-alias-7', 'cdn.shop.test', 'ops@shop.test', 'buyer@shop.test' );

	/**
	 * The clock of the test's quota and audit.
	 *
	 * @var FixedClock
	 */
	private FixedClock $clock;

	/**
	 * The test's vault: the tools and the test's own repositories share its key.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	protected function setUp(): void {
		parent::setUp();

		Capabilities::grant_defaults();
		self::unregister();
		$this->clock = new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$this->vault = self::vault();
		add_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( self::user( 'administrator' ) );
	}

	protected function tearDown(): void {
		self::unregister();
		remove_filter( 'pre_http_request', array( $this, 'no_http' ) );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http_calls, 'No request is ever sent.' );
		parent::tearDown();
	}

	public function test_each_group_registers_only_its_own_tools_with_its_annotations(): void {
		$groups = array(
			AgentSettings::READ   => self::READ,
			AgentSettings::DRAFTS => self::DRAFTS,
			AgentSettings::LOGS   => self::LOGS,
		);
		foreach ( $groups as $group => $tools ) {
			$this->register_groups( array( $group ), $this->clock, $this->vault );
			self::assertSame( $tools, self::ours(), $group . ' alone registers its own tools only.' );
			foreach ( $tools as $name ) {
				$meta = wp_get_ability( $name )?->get_meta() ?? array();
				self::assertTrue( $meta['show_in_rest'] ?? null, $name );
				self::assertNotTrue( $meta['public'] ?? null, $name . ': never public.' );
				self::assertSame( array( 'public' => false ), $meta['mcp'] ?? null, $name . ': not offered to MCP while its switch is off.' );
				self::assertSame( AgentSettings::DRAFTS !== $group, $meta['annotations']['readonly'] ?? null, $name );
				self::assertFalse( $meta['annotations']['destructive'] ?? null, $name );
				self::assertSame( AgentSettings::DRAFTS !== $group, $meta['annotations']['idempotent'] ?? null, $name );
			}
		}

		$this->register_groups( array(), $this->clock, $this->vault );
		self::assertSame( array(), self::ours() );
	}

	public function test_flows_are_read_without_their_destination_and_with_urls_and_emails_withheld(): void {
		$this->register_groups( array( AgentSettings::READ ), $this->clock, $this->vault );
		$flow = $this->live_flow( 'Orders to the shop' );

		foreach ( array( 'direct', 'rest' ) as $channel ) {
			$list = 'direct' === $channel ? self::tool( 'list-flows' ) : self::rest( 'list-flows' )->get_data();
			self::assertIsArray( $list, $channel );
			$item = self::item( $list['items'], $flow->id );
			self::assertSame( 'Orders to the shop', $item['name'] );
			self::assertTrue( $item['enabled'] );
			self::assertSame( 'wp.post.published', $item['trigger_id'] );
			self::assertSame( 1, $item['revision_no'] );

			$read = 'direct' === $channel ? self::tool( 'get-flow', array( 'id' => $flow->id ) ) : self::rest( 'get-flow', array( 'id' => $flow->id ) )->get_data();
			self::assertIsArray( $read, $channel );
			self::assertSame( 'active', $read['definition_source'] );
			self::assertSame( self::definition( self::PAYLOAD_SEEN, null ), $read['definition_json'], $channel . ': no destination; URL and email text withheld; every other value exact.' );
			self::assertSame(
				array(
					'configured'          => true,
					'method'              => 'POST',
					'body_format'         => 'json',
					'timeout_seconds'     => 15,
					'authentication_type' => 'bearer',
				),
				$read['destination']
			);
			self::assert_nothing_secret( array( $list, $read ), $channel );
		}

		$missing = self::tool( 'get-flow', array( 'id' => $flow->id + 1000 ) );
		self::assertInstanceOf( WP_Error::class, $missing );
		self::assertSame( 'webhook_craft_flow_not_found', $missing->get_error_code() );
		self::assertSame( array( $flow->id, $flow->id, $flow->id + 1000 ), self::targets( 'webhook-craft/get-flow' ), 'Each read names its flow in the audit.' );
	}

	public function test_a_new_draft_flow_is_disabled_unpublished_and_has_no_destination(): void {
		$this->register_groups( array( AgentSettings::DRAFTS ), $this->clock, $this->vault );
		$before = self::rows( Schema::FLOWS );

		$refused = array(
			'webhook_craft_agent_destination_forbidden' => self::definition( self::PAYLOAD, self::DESTINATION ),
			'webhook_craft_agent_withheld_value'        => self::definition( self::PAYLOAD_SEEN, null ),
			'webhook_craft_definition_unreadable'       => '{"schema_version":1,',
			'webhook_craft_invalid_type'                => '[]',
		);
		foreach ( $refused as $code => $json ) {
			$answer = self::tool(
				'create-draft-flow',
				array(
					'name'            => 'Refused',
					'definition_json' => $json,
				)
			);
			self::assertInstanceOf( WP_Error::class, $answer, $code );
			self::assertSame( $code, $answer->get_error_code() );
		}
		self::assertSame( $before, self::rows( Schema::FLOWS ), 'A refused candidate creates no flow.' );

		$created = self::rest(
			'create-draft-flow',
			array(
				'name'            => 'Drafted by an agent',
				'definition_json' => self::definition( self::PAYLOAD, null ),
			)
		);
		self::assertSame( 200, $created->get_status(), self::code( $created ) );
		$data = $created->get_data();
		self::assertIsArray( $data );
		self::assertFalse( $data['enabled'] );
		self::assertTrue( $data['has_draft'] );
		self::assertNull( $data['revision_no'] );
		self::assertFalse( $data['destination_configured'] );

		$flow = $this->flows()->find( $data['id'] );
		self::assertNotNull( $flow );
		self::assertFalse( $flow->enabled );
		self::assertNull( $flow->active_revision_id );
		self::assertSame( self::definition( self::PAYLOAD, null ), $this->flows()->draft( $flow ), 'The draft is the candidate, exactly, with no destination.' );
		self::assertSame( array( null, null, null, null, $flow->id ), self::targets( 'webhook-craft/create-draft-flow' ), 'The audit names the new flow; refused candidates created none.' );
	}

	public function test_a_draft_update_keeps_the_destination_the_published_revision_and_the_enabled_state(): void {
		$this->register_groups( array( AgentSettings::DRAFTS, AgentSettings::READ ), $this->clock, $this->vault );
		$flow     = $this->live_flow( 'Live flow' );
		$revision = $this->flows()->active_revision( $flow );
		$sent     = $this->flows()->definition( $revision );
		$changed  = str_replace( 'my-shop', 'my-other-shop', self::PAYLOAD );

		$stale = self::tool(
			'update-draft-flow',
			array(
				'id'              => $flow->id,
				'lock_version'    => $flow->lock_version + 1,
				'definition_json' => self::definition( $changed, null ),
			)
		);
		self::assertInstanceOf( WP_Error::class, $stale );
		self::assertSame( 'webhook_craft_flow_conflict', $stale->get_error_code() );

		$refusals = array(
			'webhook_craft_agent_destination_forbidden' => self::definition( $changed, self::DESTINATION ),
			'webhook_craft_agent_withheld_value'        => self::definition( self::PAYLOAD_SEEN, null ),
		);
		foreach ( $refusals as $code => $json ) {
			$refused = self::tool(
				'update-draft-flow',
				array(
					'id'              => $flow->id,
					'lock_version'    => $flow->lock_version,
					'definition_json' => $json,
				)
			);
			self::assertInstanceOf( WP_Error::class, $refused, $code );
			self::assertSame( $code, $refused->get_error_code() );
		}
		self::assertFalse( $this->flows()->find( $flow->id )?->has_draft, 'Nothing was written by a refused update.' );

		$updated = self::rest(
			'update-draft-flow',
			array(
				'id'              => $flow->id,
				'lock_version'    => $flow->lock_version,
				'definition_json' => self::definition( $changed, null ),
				'name'            => 'Live flow, reworded',
			)
		);
		self::assertSame( 200, $updated->get_status(), self::code( $updated ) );
		$data = $updated->get_data();
		self::assertIsArray( $data );
		self::assertTrue( $data['destination_configured'] );
		self::assertTrue( $data['enabled'] );
		self::assertSame( 'Live flow, reworded', $data['name'] );

		$after = $this->flows()->find( $flow->id );
		self::assertNotNull( $after );
		self::assertSame( self::definition( $changed, self::DESTINATION ), $this->flows()->draft( $after ), 'The draft keeps the destination the agent never saw.' );
		self::assertTrue( $after->enabled, 'Still enabled.' );
		self::assertSame( $revision->id, $after->active_revision_id, 'Still the same published revision.' );
		self::assertSame( $sent, $this->flows()->definition( $this->flows()->active_revision( $after ) ), 'What the flow sends is unchanged.' );
		self::assertContains( $revision->id, array_map( static fn ( RevisionRecord $live ): int => $live->id, $this->flows()->active_for_trigger( 'wp.post.published' ) ), 'The live flow still sends its published revision.' );

		$read = self::tool( 'get-flow', array( 'id' => $flow->id ) );
		self::assertIsArray( $read );
		self::assertSame( 'draft', $read['definition_source'] );
		self::assert_nothing_secret( array( $read, $data ), 'after update' );

		$renamed = self::tool(
			'update-draft-flow',
			array(
				'id'           => $flow->id,
				'lock_version' => $after->lock_version,
				'name'         => 'Renamed only',
			)
		);
		self::assertIsArray( $renamed );
		self::assertSame( 'Renamed only', $renamed['name'] );
		self::assertSame( self::definition( $changed, self::DESTINATION ), $this->flows()->draft( $this->flows()->find( $flow->id ) ?? $after ) );
	}

	public function test_issue_locations_that_hold_a_url_or_an_email_are_withheld(): void {
		$this->register_groups( array( AgentSettings::READ, AgentSettings::DRAFTS ), $this->clock, $this->vault );
		$flow = $this->live_flow( 'Half-finished draft' );

		// A person saved a draft whose destination and payload hold unknown members named by a
		// URL and an email; drafts may be invalid, and an unknown member is named in its issue.
		$destination = substr( self::DESTINATION, 0, -1 ) . ',"https://receiver.shop.test/private-path":1}';
		$payload     = '{"kind":"literal","value":"x","ops@shop.test":1}';
		$current     = $this->flows()->find( $flow->id );
		self::assertNotNull( $current );
		$this->flows()->save_draft( $flow->id, self::definition( $payload, $destination ), $current->lock_version, get_current_user_id() );

		foreach ( array( 'direct', 'rest' ) as $channel ) {
			$read = 'direct' === $channel ? self::tool( 'get-flow', array( 'id' => $flow->id ) ) : self::rest( 'get-flow', array( 'id' => $flow->id ) )->get_data();
			self::assertIsArray( $read, $channel );
			self::assertSame( 'draft', $read['definition_source'] );
			$pointers = array_column( $read['issues'], 'pointer' );
			self::assertContains( '/destination/[withheld]', $pointers, $channel );
			self::assertContains( '/payload/[withheld]', $pointers, $channel );
			self::assert_nothing_secret( $read, $channel );
		}

		// A draft update keeps that destination, so its issues come back too: withheld the same way.
		$after = $this->flows()->find( $flow->id );
		self::assertNotNull( $after );
		$updated = self::rest(
			'update-draft-flow',
			array(
				'id'              => $flow->id,
				'lock_version'    => $after->lock_version,
				'definition_json' => self::definition( '{"kind":"literal","value":"x"}', null ),
			)
		);
		self::assertSame( 200, $updated->get_status(), self::code( $updated ) );
		$data = $updated->get_data();
		self::assertIsArray( $data );
		self::assertContains( '/destination/[withheld]', array_column( $data['issues'], 'pointer' ) );
		self::assert_nothing_secret( $data, 'update' );
	}

	public function test_object_keys_withheld_next_to_placeholder_like_keys_never_collide(): void {
		$this->register_groups( array( AgentSettings::READ ), $this->clock, $this->vault );
		$cases = array(
			'URL key first'         => array( '{"jane@shop.test":1,"[withheld]":2}', '{"[withheld] 2":1,"[withheld]":2}' ),
			'placeholder key first' => array( '{"[withheld]":2,"jane@shop.test":1}', '{"[withheld]":2,"[withheld] 2":1}' ),
			'several and numbered'  => array( '{"a@shop.test":1,"[withheld] 2":2,"https://x.shop.test":3,"[withheld]":4,"keep":5}', '{"[withheld] 3":1,"[withheld] 2":2,"[withheld] 4":3,"[withheld]":4,"keep":5}' ),
		);

		foreach ( $cases as $label => list( $object, $seen ) ) {
			$flows   = $this->flows();
			$flow    = $flows->create( $label, get_current_user_id() );
			$payload = '{"kind":"literal","value":' . $object . '}';
			$flows->save_draft( $flow->id, self::definition( $payload, null ), $flow->lock_version, get_current_user_id() );

			$read = self::tool( 'get-flow', array( 'id' => $flow->id ) );
			self::assertIsArray( $read, $label . ': the read succeeds.' );
			self::assertSame( self::definition( '{"kind":"literal","value":' . $seen . '}', null ), $read['definition_json'], $label . ': every kept member is exact; each withheld key is unique.' );
			self::assert_nothing_secret( $read, $label );
		}
	}

	public function test_log_tools_need_view_logs_and_show_codes_only(): void {
		$this->register_groups( array( AgentSettings::LOGS ), $this->clock, $this->vault );
		$flow    = $this->live_flow( 'Logged flow' );
		$ids     = $this->deliveries( $flow, 3 );
		$table   = self::wpdb()->prefix . Schema::DELIVERIES;
		$started = gmdate( 'Y-m-d H:i:s', time() - 120 );
		self::wpdb()->update(
			$table,
			array(
				'status'           => DeliveryRecord::FAILED,
				'attempt_count'    => 5,
				'last_http_status' => 410,
				'last_error_code'  => 'webhook_craft_http_status',
				'terminal_at'      => $started,
			),
			array( 'id' => $ids[0] )
		);
		self::wpdb()->insert(
			self::wpdb()->prefix . Schema::ATTEMPTS,
			array(
				'delivery_id'             => $ids[0],
				'attempt_no'              => 1,
				'started_at'              => $started,
				'finished_at'             => $started,
				'outcome'                 => 'failed',
				'http_status'             => 410,
				'duration_ms'             => 85,
				'error_code'              => 'webhook_craft_http_status',
				'safe_message'            => 'Gone at https://receiver.shop.test/hook',
				'response_excerpt_cipher' => 'not-shown',
			)
		);
		self::wpdb()->update(
			$table,
			array(
				'status'         => DeliveryRecord::FAILED,
				'attempt_count'  => 1,
				'terminal_at'    => $started,
				'request_cipher' => null,
			),
			array( 'id' => $ids[1] )
		);

		$logs = self::rest( 'get-delivery-logs', array( 'flow_id' => $flow->id ) );
		self::assertSame( 200, $logs->get_status(), self::code( $logs ) );
		$list = $logs->get_data();
		self::assertIsArray( $list );
		self::assertSame( 3, $list['total'] );
		self::assertSame( array( 'id', 'flow_id', 'trigger_id', 'status', 'is_test', 'is_replay', 'attempt_count', 'max_attempts', 'last_http_status', 'last_error_code', 'created_at', 'next_attempt_at', 'terminal_at' ), array_keys( $list['items'][0] ) );

		$failed = self::tool( 'diagnose-delivery', array( 'id' => $ids[0] ) );
		self::assertIsArray( $failed );
		self::assertSame( array( 'webhook_craft_diagnosis_failed', 'webhook_craft_diagnosis_receiver_rejected', 'webhook_craft_diagnosis_attempts_exhausted' ), $failed['findings'] );
		self::assertSame( array( 'attempt_no', 'started_at', 'finished_at', 'outcome', 'http_status', 'duration_ms', 'error_code' ), array_keys( $failed['attempts'][0] ), 'No message or response excerpt.' );
		self::assertTrue( $failed['has_request'] );

		$erased = self::rest( 'diagnose-delivery', array( 'id' => $ids[1] ) )->get_data();
		self::assertIsArray( $erased );
		self::assertFalse( $erased['has_request'] );
		self::assertContains( 'webhook_craft_diagnosis_request_erased', $erased['findings'] );
		self::assertSame( 'webhook_craft_delivery_request_erased', $erased['replay_blocker'], 'Shown for information; the tool replays nothing.' );

		self::assert_nothing_secret( array( $list, $failed, $erased ), 'logs' );
		self::assertStringNotContainsString( 'not-shown', (string) wp_json_encode( array( $list, $failed, $erased ) ) );

		$missing = self::tool( 'diagnose-delivery', array( 'id' => $ids[2] + 1000 ) );
		self::assertInstanceOf( WP_Error::class, $missing );
		self::assertSame( 'webhook_craft_delivery_not_found', $missing->get_error_code() );
		self::assertSame( array( $ids[0], $ids[1], $ids[2] + 1000 ), self::targets( 'webhook-craft/diagnose-delivery' ) );
		self::assertSame( array( null ), self::targets( 'webhook-craft/get-delivery-logs' ) );

		// A user who manages flows but may not view logs is refused, on every channel.
		$editor = self::user( 'editor' );
		self::grant( $editor, Capabilities::MANAGE_FLOWS );
		wp_set_current_user( $editor );
		$direct = self::tool( 'diagnose-delivery', array( 'id' => $ids[0] ) );
		self::assertInstanceOf( WP_Error::class, $direct );
		self::assertSame( 'ability_invalid_permissions', $direct->get_error_code() );
		$rest = self::rest( 'get-delivery-logs' );
		self::assertSame( 'rest_ability_cannot_execute', self::code( $rest ) );
		self::assertContains( $rest->get_status(), array( 401, 403 ) );
	}

	public function test_read_and_draft_tools_need_manage_flows(): void {
		$this->register_groups( array( AgentSettings::READ, AgentSettings::DRAFTS ), $this->clock, $this->vault );
		$flow   = $this->live_flow( 'Guarded' );
		$viewer = self::user( 'editor' );
		self::grant( $viewer, Capabilities::VIEW_LOGS );
		wp_set_current_user( $viewer );

		$read = self::tool( 'get-flow', array( 'id' => $flow->id ) );
		self::assertInstanceOf( WP_Error::class, $read );
		self::assertSame( 'ability_invalid_permissions', $read->get_error_code() );
		$draft = self::rest(
			'update-draft-flow',
			array(
				'id'           => $flow->id,
				'lock_version' => $flow->lock_version,
				'name'         => 'Not allowed',
			)
		);
		self::assertSame( 'rest_ability_cannot_execute', self::code( $draft ) );
		self::assertSame( 'Guarded', $this->flows()->find( $flow->id )?->name );
		self::assertSame( array( $flow->id ), self::targets( 'webhook-craft/update-draft-flow' ), 'A refusal names its flow too.' );
	}

	/**
	 * Gives one user a capability.
	 *
	 * @param int    $user_id    User.
	 * @param string $capability Capability.
	 */
	private static function grant( int $user_id, string $capability ): void {
		$user = get_userdata( $user_id );
		self::assertInstanceOf( \WP_User::class, $user );
		$user->add_cap( $capability );
	}

	/**
	 * A published, enabled flow with the test destination.
	 *
	 * @param string $name Name.
	 */
	private function live_flow( string $name ): FlowRecord {
		$flows    = $this->flows();
		$flow     = $flows->create( $name, get_current_user_id() );
		$revision = $flows->publish( $flow->id, 'wp.post.published', 1, self::definition( self::PAYLOAD, self::DESTINATION ), $flow->lock_version, get_current_user_id() );
		$current  = $flows->find( $flow->id );
		self::assertNotNull( $current );
		self::assertSame( $revision->id, $current->active_revision_id );

		return $flows->set_enabled( $flow->id, true, $current->lock_version, get_current_user_id() );
	}

	/**
	 * Queued deliveries of a flow, with a frozen request that holds a URL and an email.
	 *
	 * @param FlowRecord $flow  Flow.
	 * @param int        $count How many.
	 * @return list<int> Their IDs, oldest first.
	 */
	private function deliveries( FlowRecord $flow, int $count ): array {
		$outbox   = new DeliveryRepository( self::wpdb(), $this->vault, new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) ) );
		$revision = $this->flows()->active_revision( $flow );
		$ids      = array();
		for ( $i = 0; $i < $count; $i++ ) {
			list( $delivery ) = $outbox->enqueue(
				new DeliverySource( $revision, wp_generate_uuid4(), 'wp.post.published', 'post', 7, hash( 'sha256', wp_generate_uuid4() ), 'email:buyer@shop.test' ),
				'{"url":"https://receiver.shop.test/hook?key=s3cret-query","body":"buyer@shop.test"}',
				null,
				'safe_only',
				5
			);

			$ids[] = $delivery->id;
		}

		return $ids;
	}

	/**
	 * A definition with this payload, and this destination or none.
	 *
	 * @param string      $payload     Payload node JSON.
	 * @param string|null $destination Destination JSON, or null for none.
	 */
	private static function definition( string $payload, ?string $destination ): string {
		return '{"schema_version":1,"trigger":{"id":"wp.post.published","options":{}},"conditions":null,"payload":' . $payload
			. ( null === $destination ? '' : ',"destination":' . $destination )
			. ',"delivery":' . self::DELIVERY . '}';
	}

	/**
	 * The flow repository over the test key.
	 */
	private function flows(): FlowRepository {
		return new FlowRepository( self::wpdb(), $this->vault, new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z' ) ) );
	}

	/**
	 * The item with an ID.
	 *
	 * @param list<array<string, mixed>> $items Items.
	 * @param int                        $id    ID.
	 * @return array<string, mixed>
	 */
	private static function item( array $items, int $id ): array {
		foreach ( $items as $item ) {
			if ( ( $item['id'] ?? null ) === $id ) {
				return $item;
			}
		}

		self::fail( 'Item ' . $id . ' is listed.' );
	}

	/**
	 * Fails if any answer holds a URL, an email or a value that must not reach an agent.
	 *
	 * @param mixed  $answers Answers.
	 * @param string $label   Label.
	 */
	private static function assert_nothing_secret( mixed $answers, string $label ): void {
		// JSON escapes and JSON Pointer escapes are read as the characters they stand for.
		$json = str_replace( array( '\/', '~1' ), '/', (string) wp_json_encode( $answers ) );
		self::assertStringNotContainsString( '://', $json, $label . ': no URL.' );
		self::assertDoesNotMatchRegularExpression( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $json, $label . ': no email.' );
		foreach ( self::SECRETS as $secret ) {
			self::assertStringNotContainsString( $secret, $json, $label . ': ' . $secret );
		}
	}

	/**
	 * Audit targets of a tool's calls, oldest first.
	 *
	 * @param string $tool Full tool name.
	 * @return list<int|null>
	 */
	private static function targets( string $tool ): array {
		$values = self::wpdb()->get_col( (string) self::wpdb()->prepare( 'SELECT target_id FROM %i WHERE ability = %s ORDER BY id', self::wpdb()->prefix . Schema::AGENT_AUDIT, $tool ) );

		return array_values( array_map( static fn ( $value ): ?int => null === $value ? null : (int) $value, $values ) );
	}

	/**
	 * Rows in a plugin table.
	 *
	 * @param string $table Table constant.
	 */
	private static function rows( string $table ): int {
		return (int) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . $table ) );
	}
}
