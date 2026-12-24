<?php
/**
 * Integration tests for event dispatch into the outbox.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use stdClass;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Application\Execution\TestDelivery;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Flow\FlowPublishException;
use WPVibes\WebhookCraft\Application\Privacy\SubjectResolverInterface;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Privacy\SiteSubjects;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * From a published post to queued deliveries (ARCHITECTURE.md §11.2 steps 1–2, example B).
 *
 * The plugin under test is active on this site, so its own hook also sees the posts created
 * here. Posts are therefore created before any flow is enabled, and their events are handed
 * to the dispatcher under test directly.
 */
final class EventDispatcherTest extends IntegrationTestCase {

	/**
	 * Vault over synthetic keys.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	/**
	 * Flow storage.
	 *
	 * @var FlowRepository
	 */
	private FlowRepository $flows;

	/**
	 * Credential storage.
	 *
	 * @var CredentialRepository
	 */
	private CredentialRepository $credentials;

	/**
	 * The outbox.
	 *
	 * @var DeliveryRepository
	 */
	private DeliveryRepository $deliveries;

	/**
	 * The trigger under test.
	 *
	 * @var PostPublished
	 */
	private PostPublished $trigger;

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
		$this->trigger     = new PostPublished( new FixedClock() );

		delete_option( DispatchHealth::OPTION );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
		self::assertSame( 0, $this->requests, 'Dispatch never sends.' );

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
	 * The `code@pointer` list of a rejected publish.
	 *
	 * @param callable $callback Publish call.
	 * @return list<string>
	 */
	private static function rejection( callable $callback ): array {
		try {
			$callback();
		} catch ( FlowPublishException $e ) {
			$codes = array();
			foreach ( $e->result->errors() as $error ) {
				$codes[] = $error->code . '@' . $error->pointer;
			}

			return $codes;
		}

		self::fail( 'The definition was published.' );
	}

	/**
	 * The dispatcher under test.
	 *
	 * @param \wpdb|null                    $wpdb      Connection for the flow reads.
	 * @param int                           $page_size Flows read per page.
	 * @param SubjectResolverInterface|null $subjects  Finds data subjects; none by default.
	 */
	private function dispatcher( ?\wpdb $wpdb = null, int $page_size = FlowRepository::FLOW_PAGE_SIZE, ?SubjectResolverInterface $subjects = null ): EventDispatcher {
		return new EventDispatcher(
			null === $wpdb ? $this->flows : new FlowRepository( $wpdb, $this->vault, new FixedClock() ),
			$this->credentials,
			$this->deliveries,
			new FlowCompiler( BuiltinCatalog::create( TriggerSet::of( array( $this->trigger ) ) ) ),
			array( PostPublished::ID => $this->trigger ),
			new FixedClock(),
			new DispatchHealth(),
			'1',
			'en_US',
			new \DateTimeZone( 'UTC' ),
			$page_size,
			null,
			$subjects
		);
	}

	/**
	 * The example B flow, as objects.
	 */
	private static function flow(): stdClass {
		$flow = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' ), false, 512, JSON_THROW_ON_ERROR );
		self::assertInstanceOf( stdClass::class, $flow );

		return $flow;
	}

	/**
	 * Creates, publishes through the lifecycle (so the definition is validated against the
	 * built-in catalog) and enables a flow.
	 *
	 * @param stdClass $definition Definition.
	 */
	private function enabled( stdClass $definition ): int {
		$lifecycle = new FlowLifecycle( $this->flows, $this->credentials, BuiltinCatalog::create( TriggerSet::of( array( $this->trigger ) ) ), $this->vault );
		$flow      = $this->flows->create( 'Content index', 1 );
		$lifecycle->publish( $flow->id, (string) wp_json_encode( $definition ), 0, 1 );
		$lifecycle->enable( $flow->id, 1, 1 );

		return $flow->id;
	}

	/**
	 * A published post and its event; created before any flow is enabled.
	 *
	 * @param string $type  Post type.
	 * @param string $title Post title.
	 * @return array{int, EventEnvelope}
	 */
	private function published( string $type = 'post', string $title = 'New article' ): array {
		$id = wp_insert_post(
			array(
				'post_title'  => $title,
				'post_type'   => $type,
				'post_status' => 'publish',
			),
			true
		);
		if ( ! is_int( $id ) ) {
			self::fail( 'The post was not created.' );
		}

		$event = $this->trigger->event( 'publish', 'draft', get_post( $id ) );
		self::assertNotNull( $event );

		return array( $id, $event );
	}

	/**
	 * Every delivery, by ID.
	 *
	 * @return list<DeliveryRecord>
	 */
	private function all(): array {
		$records = array();
		foreach ( self::column( Schema::DELIVERIES, 'id' ) as $id ) {
			$record = $this->deliveries->find( (int) $id );
			self::assertNotNull( $record );
			$records[] = $record;
		}

		return $records;
	}

	public function test_each_delivery_records_its_data_subject_hashed_and_encrypted_only(): void {
		$author = wp_insert_user(
			array(
				'user_login' => 'wc_author_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'author-subject@example.test',
			)
		);
		self::assertIsInt( $author );
		$id = wp_insert_post(
			array(
				'post_title'  => 'Authored',
				'post_status' => 'publish',
				'post_author' => $author,
			),
			true
		);
		self::assertIsInt( $id );
		$event = $this->trigger->event( 'publish', 'draft', get_post( $id ) );
		self::assertNotNull( $event );
		$this->enabled( self::flow() );

		$this->dispatcher( null, FlowRepository::FLOW_PAGE_SIZE, new SiteSubjects() )->emit( $event );

		$row = self::wpdb()->get_row( (string) self::wpdb()->prepare( 'SELECT * FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ), ARRAY_A );
		self::assertIsArray( $row );
		self::assertSame( $this->vault->subject_ref( 'user:' . $author ), $row['data_subject_ref'] );
		self::assertSame( 'user:' . $author, $this->vault->decrypt( (string) $row['data_subject_cipher'], DeliveryRepository::subject_context( (string) $row['uuid'] ) ) );
		self::assertSame( array( 'post', (string) $id ), array( $row['source_type'], $row['source_id'] ) );
		foreach ( $row as $column => $value ) {
			self::assertStringNotContainsString( 'user:' . $author, (string) $value, $column . ' holds no clear identity.' );
		}
	}

	public function test_a_subject_that_cannot_be_read_keeps_nothing_personal_and_sends_nothing(): void {
		list( , $event ) = $this->published();
		$this->enabled( self::flow() );
		$failing = new class() implements SubjectResolverInterface {
			public function subject( \WPVibes\WebhookCraft\Domain\Event\EntityReference $entity ): ?string {
				throw new \RuntimeException( 'unreadable' );
			}
		};

		$this->dispatcher( null, FlowRepository::FLOW_PAGE_SIZE, $failing )->emit( $event );

		$deliveries = $this->all();
		self::assertCount( 1, $deliveries, 'A non-identifying record of the failure is kept.' );
		self::assertSame( DeliveryRecord::PREPARATION_FAILED, $deliveries[0]->status, 'Nothing is queued or sent.' );
		self::assertSame( 'webhook_craft_subject_unresolved', $deliveries[0]->last_error_code );
		self::assertSame( array( null, null ), array( $deliveries[0]->source_type, $deliveries[0]->source_id ) );
		self::assertSame( array( '' ), self::column( Schema::DELIVERIES, 'data_subject_ref' ) );
		self::assertSame( array( '' ), self::column( Schema::DELIVERIES, 'request_cipher' ), 'No request, so nothing personal that erasure could not find.' );
		self::assertSame( 'webhook_craft_subject_unresolved', DispatchHealth::read()['last_code'] );
	}

	public function test_a_published_post_queues_the_exact_frozen_request(): void {
		list( $post_id, $event ) = $this->published();
		$flow_id                 = $this->enabled( self::flow() );

		$this->dispatcher()->emit( $event );

		$deliveries = $this->all();
		self::assertCount( 1, $deliveries );
		self::assertSame( DeliveryRecord::QUEUED, $deliveries[0]->status );
		self::assertSame( $flow_id, $deliveries[0]->flow_id );
		self::assertSame( $event->event_id, $deliveries[0]->event_uuid );
		self::assertSame( array( 'post', $post_id ), array( $deliveries[0]->source_type, $deliveries[0]->source_id ) );

		$request = json_decode( $this->deliveries->request( $deliveries[0] ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $request );
		self::assertSame( array( 1, 'POST', 'https://example.com/content-index', array(), 'application/json', 15, 'none', null ), array( $request['v'], $request['method'], $request['url'], $request['headers'], $request['content_type'], $request['timeout_seconds'], $request['authentication'], $request['credential_id'] ) );

		$post = get_post( $post_id );
		self::assertNotNull( $post );
		$expected = '{"event":"post_published","id":' . $post_id . ',"title":"New article","url":' . wp_json_encode( get_permalink( $post ), JSON_UNESCAPED_SLASHES ) . ',"published_at":"' . str_replace( ' ', 'T', $post->post_date_gmt ) . 'Z"}';
		self::assertSame( $expected, sodium_base642bin( (string) $request['body_base64'], SODIUM_BASE64_VARIANT_ORIGINAL ) );
	}

	public function test_a_test_send_of_a_record_never_blocks_or_takes_the_place_of_its_live_delivery(): void {
		list( $post_id, $event ) = $this->published();
		$flow_id                 = $this->enabled( self::flow() );
		$flow                    = $this->flows->find( $flow_id );
		self::assertNotNull( $flow );
		$set    = TriggerSet::of( array( $this->trigger ) );
		$tests  = new TestDelivery(
			static fn (): EngineCatalog => BuiltinCatalog::create( $set ),
			$set->triggers,
			$this->flows,
			$this->credentials,
			$this->deliveries,
			new FixedClock(),
			'en_US',
			wp_timezone(),
			null
		);
		$record = SampleReference::record( new EntityReference( 'post', $post_id ) );

		// A test send of the very post, before and after its live event.
		$first = $tests->queue( $flow, $record );
		$this->dispatcher()->emit( $event );
		$second = $tests->queue( $flow, $record );
		$this->dispatcher()->emit( $event );

		$live = array_values( array_filter( $this->all(), static fn ( DeliveryRecord $delivery ): bool => ! $delivery->is_test ) );
		self::assertCount( 1, $live, 'The live event queued its own delivery once, despite the test sends.' );
		self::assertSame( array( $event->event_id, 'post', $post_id, DeliveryRecord::QUEUED ), array( $live[0]->event_uuid, $live[0]->source_type, $live[0]->source_id, $live[0]->status ) );
		self::assertCount( 3, $this->all(), 'Two test sends and one live delivery.' );
		self::assertSame( array( true, true ), array( $first->is_test, $second->is_test ) );
		self::assertNotSame( $first->id, $second->id, 'Each test send is its own row.' );
		self::assertNotContains( $live[0]->id, array( $first->id, $second->id ) );
	}

	public function test_the_same_event_queues_each_flow_once(): void {
		list( , $event ) = $this->published();
		$this->enabled( self::flow() );
		$this->enabled( self::flow() );

		$this->dispatcher()->emit( $event );
		$this->dispatcher()->emit( $event );

		self::assertCount( 2, $this->all(), 'One delivery per flow, however often the event arrives.' );
	}

	public function test_conditions_and_post_types_filter_without_writing(): void {
		list( , $page ) = $this->published( 'page' );
		list( , $post ) = $this->published();

		$unmatched             = self::flow();
		$unmatched->conditions = (object) array(
			'kind'     => 'group',
			'mode'     => 'all',
			'children' => array(
				(object) array(
					'kind'     => 'rule',
					'left'     => (object) array(
						'kind' => 'field',
						'ref'  => 'post.title',
					),
					'operator' => 'equals',
					'right'    => (object) array(
						'kind'  => 'literal',
						'value' => 'Another title',
					),
				),
			),
		);
		$this->enabled( $unmatched );
		$this->enabled( self::flow() );

		$this->dispatcher()->emit( $page );
		self::assertSame( array(), $this->all(), 'Pages are not posts.' );

		$this->dispatcher()->emit( $post );
		self::assertCount( 1, $this->all(), 'Only the flow whose conditions match is queued.' );
	}

	public function test_one_flow_failing_preparation_never_blocks_another(): void {
		list( , $event ) = $this->published();

		$text                           = self::flow();
		$text->destination->body_format = 'text';
		$failing                        = $this->enabled( $text );
		$working                        = $this->enabled( self::flow() );

		$this->dispatcher()->emit( $event );

		$by_flow = array();
		foreach ( $this->all() as $delivery ) {
			$by_flow[ $delivery->flow_id ] = $delivery;
		}

		self::assertSame( DeliveryRecord::PREPARATION_FAILED, $by_flow[ $failing ]->status );
		self::assertSame( 'webhook_craft_text_body_not_string', $by_flow[ $failing ]->last_error_code );
		self::assertFalse( $by_flow[ $failing ]->has_request );
		self::assertSame( DeliveryRecord::QUEUED, $by_flow[ $working ]->status );
	}

	public function test_a_revoked_credential_is_a_preparation_failure(): void {
		list( , $event ) = $this->published();

		$credential                        = $this->credentials->create( 'Index token', CredentialType::BEARER, array(), array( 'token' => 'synthetic-token' ), 1 );
		$flow                              = self::flow();
		$flow->destination->authentication = (object) array(
			'type'       => 'bearer',
			'credential' => $credential->uuid,
		);
		$flow_id                           = $this->enabled( $flow );

		$this->dispatcher()->emit( $event );
		$queued  = $this->all()[0];
		$request = json_decode( $this->deliveries->request( $queued ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $request );
		self::assertSame( array( 'bearer', $credential->id ), array( $request['authentication'], $request['credential_id'] ) );
		self::assertStringNotContainsString( 'synthetic-token', $this->deliveries->request( $queued ), 'The secret is never frozen.' );

		$this->credentials->revoke( $credential->id );
		list( , $next ) = $this->published();
		$this->dispatcher()->emit( $next );

		$failed = array_values( array_filter( $this->all(), static fn ( DeliveryRecord $d ): bool => $d->event_uuid === $next->event_id ) );
		self::assertCount( 1, $failed );
		self::assertSame( $flow_id, $failed[0]->flow_id );
		self::assertSame( 'webhook_craft_credential_unavailable', $failed[0]->last_error_code );
	}

	public function test_an_unreadable_flow_list_is_recorded_and_never_thrown(): void {
		list( , $event ) = $this->published();
		$this->enabled( self::flow() );

		$this->dispatcher( $this->connection( array( '/^SELECT r\.id, r\.flow_id/' ) ) )->emit( $event );

		self::assertSame( array(), $this->all() );
		$health = DispatchHealth::read();
		self::assertSame( 1, $health['failures'] );
		self::assertSame( 'webhook_craft_database_error', $health['last_code'] );
	}

	public function test_publishing_checks_the_endpoint_and_header_policies(): void {
		$lifecycle = new FlowLifecycle( $this->flows, $this->credentials, BuiltinCatalog::create( TriggerSet::of( array( $this->trigger ) ) ), $this->vault );

		$private                   = self::flow();
		$private->destination->url = 'https://192.168.1.10/hook';
		$flow                      = $this->flows->create( 'Private', 1 );
		self::assertSame( array( 'webhook_craft_url_host_not_public@/destination/url' ), self::rejection( fn () => $lifecycle->publish( $flow->id, (string) wp_json_encode( $private ), 0, 1 ) ) );

		$credential                             = $this->credentials->create( 'Key', CredentialType::API_KEY_HEADER, array( 'header' => 'X-Api-Key' ), array( 'value' => 'synthetic' ), 1 );
		$collision                              = self::flow();
		$collision->destination->headers        = array(
			(object) array(
				'name'  => 'x-api-key',
				'value' => 'static',
			),
		);
		$collision->destination->authentication = (object) array(
			'type'       => 'api_key_header',
			'credential' => $credential->uuid,
		);
		self::assertSame( array( 'webhook_craft_header_reserved@/destination/headers/0/name' ), self::rejection( fn () => $lifecycle->publish( $flow->id, (string) wp_json_encode( $collision ), 0, 1 ) ) );

		$receiver                                 = self::flow();
		$receiver->delivery->receiver_idempotency = (object) array( 'header' => 'authorization' );
		self::assertSame( array( 'webhook_craft_header_reserved@/delivery/receiver_idempotency/header' ), self::rejection( fn () => $lifecycle->publish( $flow->id, (string) wp_json_encode( $receiver ), 0, 1 ) ) );

		$receiver->delivery->receiver_idempotency = (object) array( 'header' => 'X-API-KEY' );
		$receiver->destination->authentication    = $collision->destination->authentication;
		self::assertSame( array( 'webhook_craft_header_reserved@/delivery/receiver_idempotency/header' ), self::rejection( fn () => $lifecycle->publish( $flow->id, (string) wp_json_encode( $receiver ), 0, 1 ) ), 'The credential header is taken.' );

		$query                     = self::flow();
		$query->destination->url   = 'https://example.com/content-index?so%75rce=site';
		$query->destination->query = array(
			(object) array(
				'key'   => 'source',
				'value' => (object) array(
					'kind'  => 'literal',
					'value' => 'wp',
				),
			),
		);
		self::assertSame( array( 'webhook_craft_query_key_ambiguous@/destination/query/0/key' ), self::rejection( fn () => $lifecycle->publish( $flow->id, (string) wp_json_encode( $query ), 0, 1 ) ) );
	}

	public function test_every_enabled_flow_is_dispatched_past_a_full_page(): void {
		list( , $event ) = $this->published();

		// A full page of flows that do not accept posts, then one that does.
		$pages                   = self::flow();
		$pages->trigger->options = (object) array( 'post_types' => array( 'page' ) );
		for ( $i = 0; $i < FlowRepository::FLOW_PAGE_SIZE; $i++ ) {
			$this->enabled( $pages );
		}
		$last = $this->enabled( self::flow() );

		$this->dispatcher()->emit( $event );

		$deliveries = $this->all();
		self::assertCount( 1, $deliveries, 'The 201st flow is reached even though the first 200 reject the event.' );
		self::assertSame( $last, $deliveries[0]->flow_id );
		self::assertSame( 0, DispatchHealth::read()['failures'] );
	}

	public function test_pages_are_read_until_a_short_page(): void {
		list( , $event ) = $this->published();

		$flows = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$flows[] = $this->enabled( self::flow() );
		}

		$this->dispatcher( null, 2 )->emit( $event );

		$queued = array_map( static fn ( DeliveryRecord $d ): int => $d->flow_id, $this->all() );
		sort( $queued );
		self::assertSame( $flows, $queued, 'Pages of two still reach all five flows, once each.' );

		$this->dispatcher( null, 5 )->emit( $event );
		self::assertCount( 5, $this->all(), 'An exactly full last page ends with an empty one.' );
	}

	public function test_an_oversized_body_is_a_preparation_failure(): void {
		// 30,000 two-byte characters: 60,000 bytes stored, 180,000 once percent-encoded.
		list( , $event ) = $this->published( 'post', str_repeat( 'é', 30000 ) );

		$form                           = self::flow();
		$form->destination->body_format = 'form';
		$form->payload->entries         = array();
		foreach ( array( 'a', 'b', 'c' ) as $key ) {
			$form->payload->entries[] = (object) array(
				'key'   => $key,
				'value' => (object) array(
					'kind' => 'field',
					'ref'  => 'post.title',
				),
			);
		}
		$failing = $this->enabled( $form );
		$working = $this->enabled( self::flow() );

		$this->dispatcher()->emit( $event );

		$by_flow = array();
		foreach ( $this->all() as $delivery ) {
			$by_flow[ $delivery->flow_id ] = $delivery;
		}

		self::assertSame( DeliveryRecord::PREPARATION_FAILED, $by_flow[ $failing ]->status );
		self::assertSame( 'webhook_craft_body_too_large', $by_flow[ $failing ]->last_error_code );
		self::assertSame( DeliveryRecord::QUEUED, $by_flow[ $working ]->status );
	}
}
