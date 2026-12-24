<?php
/**
 * Integration tests for the delivery worker, queue and watchdog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use stdClass;
use WPVibes\WebhookCraft\Application\Execution\DeliveryWorker;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Application\Execution\FrozenRequest;
use WPVibes\WebhookCraft\Application\Execution\OutboundRequest;
use WPVibes\WebhookCraft\Application\Execution\ResponseClassifier;
use WPVibes\WebhookCraft\Application\Execution\SendGateInterface;
use WPVibes\WebhookCraft\Application\Execution\TransportResult;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Maintenance\RetentionJob;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Bootstrap\Lifecycle;
use WPVibes\WebhookCraft\Bootstrap\Plugin;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Engine\Request\HeaderPolicy;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptOutcome;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryHistory;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRetention;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\SubjectDeliveries;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\ResumeHold;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Rest\HealthController;
use WPVibes\WebhookCraft\Tests\Support\FakeTransport;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;
use WPVibes\WebhookCraft\Tests\Support\RecordingScheduler;
use WPVibes\WebhookCraft\Tests\Support\SwitchGate;

/**
 * From a queued delivery to its recorded outcome (ARCHITECTURE.md §11.2 steps 3–6, §11.3;
 * ADR-0017), with a fake transport: nothing leaves the site, and any WordPress HTTP request
 * fails the test.
 *
 * Deliveries are created as in production: a published post is dispatched to an enabled
 * flow. Time is a fixed clock; a later clock stands for a later run.
 */
final class DeliveryWorkerTest extends IntegrationTestCase {

	private const START = '2026-12-16T06:00:00Z';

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
	 * The trigger.
	 *
	 * @var PostPublished
	 */
	private PostPublished $trigger;

	/**
	 * The scheduler stand-in.
	 *
	 * @var RecordingScheduler
	 */
	private RecordingScheduler $scheduler;

	/**
	 * WordPress HTTP requests attempted during a test.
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
		$this->scheduler   = new RecordingScheduler();

		delete_option( DispatchHealth::OPTION );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), 1 );
		self::assertSame( 0, $this->requests, 'Nothing is sent through WordPress HTTP.' );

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
	 * A clock some seconds after the start.
	 *
	 * @param int $seconds Seconds after the start.
	 */
	private static function at( int $seconds ): FixedClock {
		return new FixedClock( gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( self::START ) + $seconds ) );
	}

	/**
	 * The queue at a time.
	 *
	 * @param int $seconds Seconds after the start.
	 */
	private static function queue( int $seconds = 0 ): DeliveryQueue {
		return new DeliveryQueue( self::wpdb(), self::at( $seconds ) );
	}

	/**
	 * The worker at a time.
	 *
	 * @param FakeTransport          $transport Transport.
	 * @param int                    $seconds   Seconds after the start.
	 * @param bool                   $open      Whether the send gate is open.
	 * @param \wpdb|null             $database  Connection the queue writes on; the site's by default.
	 * @param SendGateInterface|null $gate      A real gate in place of the switch.
	 */
	private function worker( FakeTransport $transport, int $seconds = 0, bool $open = true, ?\wpdb $database = null, ?SendGateInterface $gate = null ): DeliveryWorker {
		return new DeliveryWorker(
			$this->deliveries,
			new DeliveryQueue( $database ?? self::wpdb(), self::at( $seconds ) ),
			$this->flows,
			$this->credentials,
			$transport,
			$gate ?? new SwitchGate( $open ),
			new ResponseClassifier( static fn ( int $max ): int => min( 0, $max ) ),
			$this->scheduler,
			self::at( $seconds ),
			new DispatchHealth()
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
	 * The lifecycle over this test's storage.
	 */
	private function lifecycle(): FlowLifecycle {
		return new FlowLifecycle( $this->flows, $this->credentials, BuiltinCatalog::create( TriggerSet::of( array( $this->trigger ) ) ), $this->vault );
	}

	/**
	 * Creates, publishes and enables a flow.
	 *
	 * @param stdClass $definition Definition.
	 */
	private function enabled( stdClass $definition ): int {
		$flow = $this->flows->create( 'Content index', 1 );
		$this->lifecycle()->publish( $flow->id, (string) wp_json_encode( $definition ), 0, 1 );
		$this->lifecycle()->enable( $flow->id, 1, 1 );

		return $flow->id;
	}

	/**
	 * Queues one delivery for a flow, as a published post does, and returns it. The post is
	 * created with every flow disabled, so the plugin's own hook queues nothing.
	 *
	 * @param stdClass $definition Definition.
	 * @return array{int, DeliveryRecord} The flow ID and the delivery.
	 */
	private function queued( stdClass $definition ): array {
		$id = wp_insert_post(
			array(
				'post_title'  => 'New article',
				'post_type'   => 'post',
				'post_status' => 'publish',
			),
			true
		);
		if ( ! is_int( $id ) ) {
			self::fail( 'The post was not created.' );
		}

		$event = $this->trigger->event( 'publish', 'draft', get_post( $id ) );
		self::assertNotNull( $event );

		$flow_id   = $this->enabled( $definition );
		$scheduler = new RecordingScheduler();
		( new EventDispatcher( $this->flows, $this->credentials, $this->deliveries, new FlowCompiler( BuiltinCatalog::create( TriggerSet::of( array( $this->trigger ) ) ) ), array( PostPublished::ID => $this->trigger ), new FixedClock( self::START ), new DispatchHealth(), '1', 'en_US', new \DateTimeZone( 'UTC' ), FlowRepository::FLOW_PAGE_SIZE, $scheduler ) )->emit( $event );

		$ids = self::column( Schema::DELIVERIES, 'id' );
		self::assertCount( 1, $ids );
		$delivery = $this->deliveries->find( (int) $ids[0] );
		self::assertNotNull( $delivery );
		self::assertSame( DeliveryRecord::QUEUED, $delivery->status );
		self::assertSame( array( array( $delivery->id, (int) strtotime( self::START ) ) ), $scheduler->deliveries, 'Its first attempt is scheduled once.' );

		return array( $flow_id, $delivery );
	}

	/**
	 * A delivery, read again.
	 *
	 * @param int $id Delivery ID.
	 */
	private function reread( int $id ): DeliveryRecord {
		$delivery = $this->deliveries->find( $id );
		self::assertNotNull( $delivery );

		return $delivery;
	}

	/**
	 * A delivery's attempts, as attempt number, outcome, HTTP status and error code.
	 *
	 * @param int $id Delivery ID.
	 * @return list<array{int, string, int|null, string|null}>
	 */
	private static function attempts( int $id ): array {
		$attempts = array();
		foreach ( ( new DeliveryHistory( self::wpdb() ) )->attempts( $id ) as $attempt ) {
			self::assertNotNull( $attempt->finished_at, 'Every attempt is closed.' );
			$attempts[] = array( $attempt->attempt_no, $attempt->outcome, $attempt->http_status, $attempt->error_code );
		}

		return $attempts;
	}

	/**
	 * A header's values in a request.
	 *
	 * @param OutboundRequest $request Request.
	 * @param string          $name    Header name.
	 * @return list<string>
	 */
	private static function header( OutboundRequest $request, string $name ): array {
		$values = array();
		foreach ( $request->headers as $header ) {
			if ( 0 === strcasecmp( $header[0], $name ) ) {
				$values[] = $header[1];
			}
		}

		return $values;
	}

	public function test_a_queued_delivery_is_sent_once_with_its_frozen_request_and_ids(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$frozen             = FrozenRequest::decode( $this->deliveries->request( $delivery ) );
		$transport          = new FakeTransport( array( TransportResult::response( 202, null, 40 ) ) );

		$this->worker( $transport )->run( $delivery->id );
		$this->worker( $transport )->run( $delivery->id );

		self::assertCount( 1, $transport->requests, 'A delivered delivery is never sent again.' );
		$request = $transport->requests[0];
		self::assertSame( array( $frozen->method, $frozen->url, $frozen->body, $frozen->timeout_seconds ), array( $request->method, $request->url, $request->body, $request->timeout_seconds ) );
		self::assertSame( array( $delivery->uuid ), self::header( $request, HeaderPolicy::DELIVERY_ID_HEADER ) );
		self::assertSame( array( $delivery->event_uuid ), self::header( $request, HeaderPolicy::EVENT_ID_HEADER ) );
		self::assertSame( array(), self::header( $request, 'Authorization' ) );
		self::assertCount( 1, self::header( $request, 'Content-Type' ) );

		$after = $this->reread( $delivery->id );
		self::assertSame( array( DeliveryRecord::DELIVERED, 1, '2026-12-16 06:00:00' ), array( $after->status, $after->attempt_count, $after->terminal_at ) );
		self::assertSame( '202', self::value( Schema::DELIVERIES, 'last_http_status', $delivery->id ) );
		self::assertNull( self::value( Schema::DELIVERIES, 'lease_token', $delivery->id ) );
		self::assertSame( array( array( 1, AttemptOutcome::DELIVERED, 202, null ) ), self::attempts( $delivery->id ) );
		self::assertSame( '40', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT duration_ms FROM %i WHERE delivery_id = %d', self::wpdb()->prefix . Schema::ATTEMPTS, $delivery->id ) ) );
	}

	public function test_safe_only_never_resends_a_server_error(): void {
		list( , $failed ) = $this->queued( self::flow() );
		$this->worker( new FakeTransport( array( TransportResult::response( 503, '30', 5 ) ) ) )->run( $failed->id );

		self::assertSame( DeliveryRecord::FAILED, $this->reread( $failed->id )->status );
		self::assertSame( array( array( 1, AttemptOutcome::HTTP_ERROR, 503, 'webhook_craft_http_503' ) ), self::attempts( $failed->id ) );
		self::assertSame( array(), $this->scheduler->deliveries );
	}

	public function test_safe_only_never_resends_an_unknown_outcome(): void {
		list( , $unknown ) = $this->queued( self::flow() );
		$this->worker( new FakeTransport( array( TransportResult::unknown( 'webhook_craft_timeout', 15000 ) ) ) )->run( $unknown->id );

		self::assertSame( array( DeliveryRecord::UNKNOWN, 'webhook_craft_timeout' ), array( $this->reread( $unknown->id )->status, $this->reread( $unknown->id )->last_error_code ) );
		self::assertSame( array(), $this->scheduler->deliveries );
	}

	public function test_a_retry_waits_its_backoff_and_resends_the_identical_frozen_request(): void {
		$flow                       = self::flow();
		$flow->delivery->retry_mode = 'at_least_once';
		list( $flow_id, $delivery ) = $this->queued( $flow );
		$transport                  = new FakeTransport( array( TransportResult::response( 503, null, 5 ), TransportResult::response( 200, null, 5 ) ) );

		$this->worker( $transport )->run( $delivery->id );

		$waiting = $this->reread( $delivery->id );
		self::assertSame( array( DeliveryRecord::RETRY_WAIT, '2026-12-16 06:01:00', 1 ), array( $waiting->status, $waiting->next_attempt_at, $waiting->attempt_count ) );
		self::assertSame( array( array( $delivery->id, (int) strtotime( '2026-12-16T06:01:00Z' ) ) ), $this->scheduler->deliveries );

		$this->worker( $transport, 30 )->run( $delivery->id );
		self::assertCount( 1, $transport->requests, 'Not due yet.' );

		// Editing and republishing the flow changes future deliveries, never a queued one.
		$edited                   = self::flow();
		$edited->destination->url = 'https://example.com/other-index';
		$record                   = $this->flows->find( $flow_id );
		self::assertNotNull( $record );
		$this->lifecycle()->publish( $flow_id, (string) wp_json_encode( $edited ), $record->lock_version, 1 );

		$this->worker( $transport, 60 )->run( $delivery->id );

		self::assertCount( 2, $transport->requests );
		self::assertSame( array( $transport->requests[0]->url, $transport->requests[0]->body ), array( $transport->requests[1]->url, $transport->requests[1]->body ), 'A retry sends the same bytes.' );
		self::assertSame( self::header( $transport->requests[0], HeaderPolicy::DELIVERY_ID_HEADER ), self::header( $transport->requests[1], HeaderPolicy::DELIVERY_ID_HEADER ) );
		self::assertSame( DeliveryRecord::DELIVERED, $this->reread( $delivery->id )->status );
		self::assertSame( array( array( 1, AttemptOutcome::HTTP_ERROR, 503, 'webhook_craft_http_503' ), array( 2, AttemptOutcome::DELIVERED, 200, null ) ), self::attempts( $delivery->id ) );
	}

	public function test_the_attempt_limit_ends_retries(): void {
		$flow                         = self::flow();
		$flow->delivery->retry_mode   = 'at_least_once';
		$flow->delivery->max_attempts = 2;
		list( , $delivery )           = $this->queued( $flow );
		$transport                    = new FakeTransport( array( TransportResult::unknown( 'webhook_craft_timeout', 1 ), TransportResult::unknown( 'webhook_craft_timeout', 1 ), TransportResult::response( 200, null, 1 ) ) );

		$this->worker( $transport )->run( $delivery->id );
		$this->worker( $transport, 3600 )->run( $delivery->id );
		$this->worker( $transport, 7200 )->run( $delivery->id );

		self::assertCount( 2, $transport->requests );
		self::assertSame( array( DeliveryRecord::UNKNOWN, 2 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->attempt_count ) );
	}

	public function test_a_receiver_that_asserts_idempotency_gets_the_key_and_safe_retries(): void {
		$flow                                 = self::flow();
		$flow->delivery->receiver_idempotency = (object) array( 'header' => 'Idempotency-Key' );
		list( , $delivery )                   = $this->queued( $flow );
		$transport                            = new FakeTransport( array( TransportResult::response( 429, '120', 5 ) ) );

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( array( $delivery->idempotency_key ), self::header( $transport->requests[0], 'Idempotency-Key' ) );
		self::assertSame( array( DeliveryRecord::RETRY_WAIT, '2026-12-16 06:02:00' ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->next_attempt_at ), 'Retry-After is honoured.' );
	}

	/**
	 * Queues a delivery for a flow that authenticates with a bearer credential.
	 *
	 * @return array{int, DeliveryRecord} The credential ID and the delivery.
	 */
	private function queued_with_credential(): array {
		$credential                        = $this->credentials->create( 'Index token', CredentialType::BEARER, array(), array( 'token' => 'synthetic-token' ), 1 );
		$flow                              = self::flow();
		$flow->destination->authentication = (object) array(
			'type'       => 'bearer',
			'credential' => $credential->uuid,
		);
		list( , $delivery )                = $this->queued( $flow );

		return array( $credential->id, $delivery );
	}

	public function test_authentication_is_attached_at_send_time_from_the_current_secret(): void {
		list( $credential_id, $delivery ) = $this->queued_with_credential();
		$this->credentials->rotate_secret( $credential_id, array( 'token' => 'synthetic-rotated' ) );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( array( 'Bearer synthetic-rotated' ), self::header( $transport->requests[0], 'Authorization' ) );
		self::assertSame( DeliveryRecord::DELIVERED, $this->reread( $delivery->id )->status );
	}

	public function test_a_revoked_credential_blocks_without_an_attempt(): void {
		list( $credential_id, $delivery ) = $this->queued_with_credential();
		$this->credentials->revoke( $credential_id );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::BLOCKED, 'webhook_craft_credential_unavailable', 0 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->last_error_code, $this->reread( $delivery->id )->attempt_count ) );
	}

	public function test_a_disabled_flow_cancels_its_waiting_deliveries(): void {
		list( $flow_id, $delivery ) = $this->queued( self::flow() );
		$record                     = $this->flows->find( $flow_id );
		self::assertNotNull( $record );
		$this->lifecycle()->disable( $flow_id, $record->lock_version, 1 );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::CANCELLED, 'webhook_craft_flow_disabled' ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->last_error_code ) );
		self::assertSame( array(), self::attempts( $delivery->id ) );
	}

	public function test_a_test_send_goes_out_while_its_flow_is_disabled(): void {
		list( $flow_id, $delivery ) = $this->queued( self::flow() );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'is_test' => 1 ), array( 'id' => $delivery->id ) );
		$record = $this->flows->find( $flow_id );
		self::assertNotNull( $record );
		$this->lifecycle()->disable( $flow_id, $record->lock_version, 1 );
		$transport = new FakeTransport( array( TransportResult::response( 202, null, 5 ) ) );

		$this->worker( $transport )->run( $delivery->id );

		self::assertCount( 1, $transport->requests, 'D37: a test send does not need the flow enabled.' );
		self::assertSame( DeliveryRecord::DELIVERED, $this->reread( $delivery->id )->status );
	}

	public function test_a_test_send_of_a_deleted_flow_is_cancelled(): void {
		list( $deleted_flow, $deleted ) = $this->queued( self::flow() );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'is_test' => 1 ), array( 'id' => $deleted->id ) );
		self::wpdb()->update( self::wpdb()->prefix . Schema::FLOWS, array( 'deleted_at' => self::START ), array( 'id' => $deleted_flow ) );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $deleted->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::CANCELLED, 'webhook_craft_flow_disabled' ), array( $this->reread( $deleted->id )->status, $this->reread( $deleted->id )->last_error_code ) );
	}

	public function test_a_closed_send_gate_holds_deliveries_without_an_attempt(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$transport          = new FakeTransport();

		$this->worker( $transport, 0, false )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::QUEUED, 0 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->attempt_count ) );
		self::assertSame( array(), self::attempts( $delivery->id ) );
	}

	public function test_no_transaction_or_row_lock_is_held_while_a_request_is_sent(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$transport          = new FakeTransport( array( TransportResult::response( 202, null, 5 ) ) );
		$other              = $this->connection();
		$seen               = array();
		$table              = self::wpdb()->prefix . Schema::DELIVERIES;

		// While the request is "on the wire", another session sees the committed claim and can
		// lock the row at once: the worker holds no transaction or row lock across the send.
		$transport->during = static function () use ( $other, $table, $delivery, &$seen ): void {
			$seen[] = (string) $other->get_var( (string) $other->prepare( 'SELECT status FROM %i WHERE id = %d', $table, $delivery->id ) );
			$other->query( 'START TRANSACTION' );
			$seen[] = (string) $other->get_var( (string) $other->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE NOWAIT', $table, $delivery->id ) );
			$seen[] = $other->last_error;
			$other->query( 'ROLLBACK' );
		};
		$this->worker( $transport )->run( $delivery->id );

		self::assertCount( 1, $transport->requests, 'Sent once.' );
		self::assertSame( array( DeliveryRecord::SENDING, (string) $delivery->id, '' ), $seen, 'The claim was committed before the send, and the row was free to lock.' );
		self::assertSame( DeliveryRecord::DELIVERED, $this->reread( $delivery->id )->status );
	}

	public function test_a_delivery_erased_after_its_claim_is_blocked_and_never_sent(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'data_subject_ref' => $this->vault->subject_ref( 'user:9' ) ), array( 'id' => $delivery->id ) );
		$transport = new FakeTransport( array( TransportResult::response( 202, null, 5 ) ) );

		// Erased on the site's connection once it is claimed, just before its request is read.
		$connection = $this->connection();
		$connection->before['/^SELECT request_cipher FROM/'] = function (): void {
			self::assertSame( DeliveryRecord::SENDING, $this->reread_status() );
			self::assertSame( 1, ( new SubjectDeliveries( self::wpdb(), new FixedClock( self::START ) ) )->erase( $this->vault->subject_refs( 'user:9' ), 10 )['erased'] );
		};
		( new DeliveryWorker( new DeliveryRepository( $connection, $this->vault, new FixedClock( self::START ) ), new DeliveryQueue( self::wpdb(), self::at( 0 ) ), $this->flows, $this->credentials, $transport, new SwitchGate( true ), new ResponseClassifier( static fn ( int $max ): int => min( 0, $max ) ), $this->scheduler, self::at( 0 ), new DispatchHealth() ) )->run( $delivery->id );

		self::assertSame( array(), $connection->before, 'The erasure ran.' );
		self::assertSame( array(), $transport->requests, 'Nothing is sent.' );
		$after = $this->reread( $delivery->id );
		self::assertSame( array( DeliveryRecord::BLOCKED, 'webhook_craft_delivery_request_erased' ), array( $after->status, $after->last_error_code ), 'Blocked for good, not retried.' );
	}

	/**
	 * The status of the only delivery, read on the site's connection.
	 */
	private function reread_status(): string {
		return (string) self::wpdb()->get_var( (string) self::wpdb()->prepare( 'SELECT status FROM %i', self::wpdb()->prefix . Schema::DELIVERIES ) );
	}

	public function test_work_that_waited_more_than_seven_days_is_never_sent(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$transport          = new FakeTransport( array( TransportResult::response( 202, null, 5 ) ) );
		$week               = DeliveryRetention::MAX_WAITING_DAYS * DAY_IN_SECONDS;

		// Held for the whole week, then sending resumes before any retention pass has run.
		$this->worker( $transport, $week - 60, false )->run( $delivery->id );
		self::assertSame( DeliveryRecord::QUEUED, $this->reread( $delivery->id )->status );
		$this->worker( $transport, $week + 1 )->run( $delivery->id );

		self::assertSame( array(), $transport->requests, 'Nothing is sent after seven days, whatever ran first.' );
		$after = $this->reread( $delivery->id );
		self::assertSame( array( DeliveryRecord::CANCELLED, DeliveryRetention::WAITING_EXPIRED, 0 ), array( $after->status, $after->last_error_code, $after->attempt_count ) );
		self::assertSame( array(), self::attempts( $delivery->id ) );
		self::assertSame( array( 1, gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( self::START ) + $week + 1 ) ), $this->health_expired( $week + 1 ), 'Health reports what the worker cancelled.' );
	}

	/**
	 * What `GET /health` reports for expired waiting deliveries: the count and the last time.
	 * Read from the database on each call.
	 *
	 * @param int $seconds When it is read, in seconds after the start.
	 * @return array{mixed, mixed}
	 * @phpstan-impure
	 */
	private function health_expired( int $seconds ): array {
		$data = ( new HealthController( Plugin::rest_services( $this->vault ), self::at( $seconds ) ) )->get()->get_data();
		self::assertIsArray( $data );
		self::assertIsArray( $data['retention'] );

		return array( $data['retention']['waiting_expired'], $data['retention']['last_expired_at'] );
	}

	public function test_the_waiting_limit_counts_from_creation_for_a_retrying_delivery(): void {
		list( , $retrying ) = $this->queued( self::flow() );
		self::wpdb()->update( self::wpdb()->prefix . Schema::DELIVERIES, array( 'status' => DeliveryRecord::RETRY_WAIT ), array( 'id' => $retrying->id ) );
		$transport = new FakeTransport( array( TransportResult::response( 202, null, 5 ) ) );
		$week      = DeliveryRetention::MAX_WAITING_DAYS * DAY_IN_SECONDS;

		$this->worker( $transport, $week - 1 )->run( $retrying->id );
		self::assertCount( 1, $transport->requests, 'Just inside the limit it is still sent.' );
		self::assertSame( DeliveryRecord::DELIVERED, $this->reread( $retrying->id )->status );
	}

	public function test_a_backlog_larger_than_a_retention_batch_is_never_sent(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$table              = self::wpdb()->prefix . Schema::DELIVERIES;
		for ( $copy = 0; $copy < 250; $copy++ ) {
			// Copies of the waiting delivery, each with its own identity; never decrypted here.
			self::wpdb()->query(
				(string) self::wpdb()->prepare(
					'INSERT INTO %i (uuid, flow_id, revision_id, event_uuid, trigger_id, source_type, source_id, is_test, dedupe_hash, status, request_cipher, idempotency_key, retry_mode, attempt_count, max_attempts, next_attempt_at, created_at, updated_at)
					SELECT UUID(), flow_id, revision_id, UUID(), trigger_id, source_type, source_id, is_test, SHA2(UUID(), 256), status, request_cipher, SHA2(UUID(), 256), retry_mode, attempt_count, max_attempts, next_attempt_at, created_at, updated_at FROM %i WHERE id = %d',
					$table,
					$table,
					$delivery->id
				)
			);
		}
		$week = DeliveryRetention::MAX_WAITING_DAYS * DAY_IN_SECONDS;

		self::assertSame( 200, ( new DeliveryRetention( self::wpdb(), self::at( $week + 1 ) ) )->expire_waiting( 200 ) );
		$left = self::wpdb()->get_col( self::wpdb()->prepare( 'SELECT id FROM %i WHERE status = %s ORDER BY id DESC', $table, DeliveryRecord::QUEUED ) );
		self::assertCount( 51, $left, 'One pass leaves the rest of the backlog waiting.' );

		$transport = new FakeTransport();
		foreach ( $left as $id ) {
			$this->worker( $transport, $week + 1 )->run( (int) $id );
		}
		self::assertSame( array(), $transport->requests );
		self::assertSame( '0', self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s', $table, DeliveryRecord::CANCELLED ) ) );
		self::assertSame( '0', self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::ATTEMPTS ) ) );

		// Health counts all 251 once, whichever step cancelled them, also after another pass.
		$expected = array( 251, gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( self::START ) + $week + 1 ) );
		self::assertSame( $expected, $this->health_expired( $week + 1 ) );
		( new RetentionJob( new DeliveryRetention( self::wpdb(), self::at( $week + 120 ) ), self::at( $week + 120 ) ) )->run();
		self::assertSame( $expected, $this->health_expired( $week + 120 ) );
	}

	public function test_a_proxy_in_the_environment_holds_deliveries_without_an_attempt(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$transport          = new FakeTransport();
		$proxy              = SiteSendGate::proxy_configured( static fn ( string $name ): string|false => 'HTTPS_PROXY' === $name ? 'http://proxy.example.com:3128' : false );
		$gate               = new SiteSendGate( 'production', true, 'shop.example.com', 'shop.example.com', false, true, $proxy );

		$this->worker( $transport, 0, true, null, $gate )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::QUEUED, 0 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->attempt_count ) );
		self::assertSame( array(), self::attempts( $delivery->id ) );
	}

	public function test_an_unreadable_request_is_never_sent(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET request_cipher = %s WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, 'not-a-sealed-record', $delivery->id ) );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		$after = $this->reread( $delivery->id );
		self::assertSame( DeliveryRecord::RETRY_WAIT, $after->status, 'Proven not sent, so it may be retried.' );
		self::assertSame( AttemptOutcome::NOT_SENT, self::attempts( $delivery->id )[0][1] );
		self::assertSame( 1, preg_match( '/^webhook_craft_vault_/', (string) $after->last_error_code ) );
	}

	public function test_only_one_of_two_concurrent_claims_wins(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$other              = $this->connection();
		$loser              = new DeliveryQueue( $other, self::at( 0 ) );
		$winner             = null;
		$other->before      = array(
			'/^UPDATE .* SET status = /' => static function () use ( $delivery, &$winner ): void {
				$winner = self::queue()->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS );
			},
		);

		self::assertNull( $loser->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS ) );
		self::assertNotNull( $winner );
		self::assertSame( 1, $winner->attempt_no );
		self::assertSame( array( DeliveryRecord::SENDING, 1 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->attempt_count ) );
		self::assertSame( '1', (string) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i WHERE delivery_id = %d', self::wpdb()->prefix . Schema::ATTEMPTS, $delivery->id ) ) );
	}

	public function test_an_expired_lease_becomes_unknown_and_its_late_writer_changes_nothing(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$claim              = self::queue()->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS );
		self::assertNotNull( $claim );

		self::assertSame( 0, self::queue( 119 )->expire_leases( 50 ), 'The lease still holds.' );
		self::assertSame( 1, self::queue( 121 )->expire_leases( 50 ) );
		self::assertFalse( self::queue( 122 )->finish( $claim, new AttemptOutcome( DeliveryRecord::DELIVERED, AttemptOutcome::DELIVERED, 200 ) ) );

		self::assertSame( array( DeliveryRecord::UNKNOWN, 'webhook_craft_lease_expired' ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->last_error_code ) );
		self::assertSame( array( array( 1, AttemptOutcome::LEASE_EXPIRED, null, 'webhook_craft_lease_expired' ) ), self::attempts( $delivery->id ) );
		self::assertNull( self::queue( 200 )->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS ), 'An unknown outcome is never resent.' );
	}

	public function test_a_worker_that_loses_its_lease_mid_send_records_it_in_health(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$transport          = new FakeTransport();
		$transport->during  = static function (): void {
			self::queue( 600 )->expire_leases( 50 );
		};

		$this->worker( $transport )->run( $delivery->id );

		self::assertSame( DeliveryRecord::UNKNOWN, $this->reread( $delivery->id )->status, 'The watchdog’s result stands.' );
		self::assertSame( 'webhook_craft_lease_lost', DispatchHealth::read()['last_code'] );
	}

	public function test_the_watchdog_expires_leases_and_reschedules_due_deliveries(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$health             = new DispatchHealth();

		self::assertSame(
			array(
				'expired'   => 0,
				'scheduled' => 1,
				'errors'    => array(),
			),
			( new Watchdog( self::queue( 10 ), $this->scheduler, $health ) )->run()
		);
		self::assertSame( $delivery->id, $this->scheduler->deliveries[0][0] );

		self::assertNotNull( self::queue( 10 )->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS ) );
		self::assertSame(
			array(
				'expired'   => 1,
				'scheduled' => 0,
				'errors'    => array(),
			),
			( new Watchdog( self::queue( 1000 ), $this->scheduler, $health ) )->run()
		);
		self::assertSame( DeliveryRecord::UNKNOWN, $this->reread( $delivery->id )->status );
	}

	public function test_a_closed_send_gate_holds_deliveries_from_the_watchdog_too(): void {
		list( , $held ) = $this->queued( self::flow() );

		$result = ( new Watchdog( self::queue( 10 ), $this->scheduler, new DispatchHealth(), new SwitchGate( false ) ) )->run();

		self::assertSame( 0, $result['scheduled'] );
		self::assertSame( array(), $this->scheduler->deliveries, 'Held, so no job is made.' );
		self::assertSame( DeliveryRecord::QUEUED, $this->reread( $held->id )->status );
	}

	public function test_a_watchdog_behind_a_closed_gate_still_expires_leases(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		self::assertNotNull( self::queue()->claim( $delivery->id, DeliveryWorker::LEASE_SECONDS ) );

		$result = ( new Watchdog( self::queue( 1000 ), $this->scheduler, new DispatchHealth(), new SwitchGate( false ) ) )->run();

		self::assertSame( 1, $result['expired'] );
		self::assertSame( DeliveryRecord::UNKNOWN, $this->reread( $delivery->id )->status );
	}

	/**
	 * The site's gate, open in every respect but the resume hold as stored now.
	 */
	private static function production_gate(): SiteSendGate {
		return new SiteSendGate( 'production', true, 'shop.example.com', 'shop.example.com', false !== get_option( ResumeHold::OPTION ), true, false );
	}

	/**
	 * Asserts a waiting delivery is neither sent nor attempted behind the stored hold.
	 *
	 * @param int $delivery_id Delivery.
	 */
	private function assert_held( int $delivery_id ): void {
		$transport = new FakeTransport();

		$this->worker( $transport, 0, true, null, self::production_gate() )->run( $delivery_id );

		self::assertSame( 'webhook_craft_resume_required', self::production_gate()->reason() );
		self::assertSame( array(), $transport->requests );
		self::assertSame( array(), self::attempts( $delivery_id ) );
		self::assertSame( DeliveryRecord::QUEUED, $this->reread( $delivery_id )->status );
	}

	public function test_activation_with_nothing_waiting_leaves_no_hold(): void {
		delete_option( ResumeHold::OPTION );

		Lifecycle::activate( false );

		self::assertFalse( get_option( ResumeHold::OPTION ) );
		self::assertNull( self::production_gate()->reason() );
	}

	public function test_reactivation_with_waiting_deliveries_requires_a_resume_acknowledgement(): void {
		delete_option( ResumeHold::OPTION );
		list( , $delivery ) = $this->queued( self::flow() );

		Lifecycle::activate( false );

		self::assertSame( ResumeHold::REQUIRED, get_option( ResumeHold::OPTION ) );
		$this->assert_held( $delivery->id );

		Lifecycle::activate( false );
		self::assertSame( ResumeHold::REQUIRED, get_option( ResumeHold::OPTION ), 'Another activation never weakens it.' );

		delete_option( ResumeHold::OPTION );
	}

	public function test_a_migration_blocked_during_activation_is_settled_on_a_later_boot(): void {
		delete_option( ResumeHold::OPTION );
		list( , $delivery ) = $this->queued( self::flow() );
		$pending            = static fn (): string => '2';
		$other              = $this->connection();
		$lock               = (string) self::wpdb()->get_var( self::wpdb()->prepare( "SELECT CONCAT('webhook_craft_migrate_', LEFT(SHA2(CONCAT(DATABASE(), '.', %s), 256), 32))", self::wpdb()->prefix ) );
		self::assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		add_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );

		try {
			Lifecycle::activate( false );
			self::assertSame( Migrator::PENDING, Plugin::migrator()->status(), 'The migration could not run.' );
		} finally {
			remove_filter( 'pre_option_' . Migrator::VERSION_OPTION, $pending );
			$other->query( (string) $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		self::assertSame( ResumeHold::UNVERIFIED, get_option( ResumeHold::OPTION ), 'Unverified, and so held.' );
		$this->assert_held( $delivery->id );

		// A later boot finds the schema current and settles the hold as activation would have.
		ResumeHold::settle( Plugin::migrator()->status(), self::queue() );

		self::assertSame( ResumeHold::REQUIRED, get_option( ResumeHold::OPTION ) );
		$this->assert_held( $delivery->id );

		delete_option( ResumeHold::OPTION );
	}

	public function test_an_unverified_hold_is_lifted_only_when_the_queue_is_shown_empty(): void {
		update_option( ResumeHold::OPTION, ResumeHold::UNVERIFIED, true );

		ResumeHold::settle( Migrator::PENDING, self::queue() );
		self::assertSame( ResumeHold::UNVERIFIED, get_option( ResumeHold::OPTION ), 'Not on a schema that is not current.' );

		$broken = $this->connection( array( '/^SELECT COUNT\(\*\) FROM .*webhook_craft_deliveries/' ) );
		ResumeHold::settle( Migrator::CURRENT, new DeliveryQueue( $broken, self::at( 0 ) ) );
		self::assertSame( ResumeHold::UNVERIFIED, get_option( ResumeHold::OPTION ), 'Not when the queue cannot be read.' );

		ResumeHold::settle( Migrator::CURRENT, self::queue() );
		self::assertFalse( get_option( ResumeHold::OPTION ) );
	}

	public function test_a_hold_that_cannot_be_written_stays_in_its_stronger_state(): void {
		update_option( ResumeHold::OPTION, ResumeHold::UNVERIFIED, true );
		list( , $delivery ) = $this->queued( self::flow() );
		$refuse             = static fn ( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . ResumeHold::OPTION, $refuse, 10, 2 );

		try {
			ResumeHold::settle( Migrator::CURRENT, self::queue() );
		} finally {
			remove_filter( 'pre_update_option_' . ResumeHold::OPTION, $refuse, 10 );
		}

		self::assertSame( ResumeHold::UNVERIFIED, get_option( ResumeHold::OPTION ) );
		$this->assert_held( $delivery->id );

		delete_option( ResumeHold::OPTION );
	}

	public function test_activation_fails_when_the_hold_cannot_be_stored(): void {
		delete_option( ResumeHold::OPTION );
		$refuse  = static fn ( $value, $old ) => $old;
		$handler = static function ( $message ): void {
			throw new \RuntimeException( esc_html( is_string( $message ) ? $message : 'wp_die' ) );
		};
		$die     = static fn (): \Closure => $handler;
		add_filter( 'pre_update_option_' . ResumeHold::OPTION, $refuse, 10, 2 );
		add_filter( 'wp_die_handler', $die );

		try {
			Lifecycle::activate( false );
			self::fail( 'Activation must not complete without a stored hold.' );
		} catch ( \RuntimeException $e ) {
			self::assertStringContainsString( 'could not save a required setting', $e->getMessage() );
		} finally {
			remove_filter( 'pre_update_option_' . ResumeHold::OPTION, $refuse, 10 );
			remove_filter( 'wp_die_handler', $die );
		}

		self::assertFalse( get_option( ResumeHold::OPTION ) );
	}

	public function test_history_lists_outcomes_but_never_the_request(): void {
		list( $flow_id, $delivery ) = $this->queued( self::flow() );
		$this->worker( new FakeTransport( array( TransportResult::response( 404, null, 7 ) ) ) )->run( $delivery->id );
		$history = new DeliveryHistory( self::wpdb() );

		$page = $history->deliveries( $flow_id );
		self::assertCount( 1, $page );
		self::assertSame( array( $delivery->uuid, DeliveryRecord::FAILED, 404, 'webhook_craft_http_404', 1 ), array( $page[0]->uuid, $page[0]->status, $page[0]->last_http_status, $page[0]->last_error_code, $page[0]->attempt_count ) );
		self::assertSame( array(), $history->deliveries( null, DeliveryRecord::DELIVERED ) );
		self::assertSame( array(), $history->deliveries( null, null, $delivery->id ) );
		self::assertCount( 1, $history->attempts( $delivery->id ) );

		$shown = (string) wp_json_encode( array( $page, $history->attempts( $delivery->id ) ) );
		self::assertStringNotContainsString( 'example.com', $shown );
		self::assertStringNotContainsString( $delivery->idempotency_key, $shown );
		self::assertSame( 'webhook_craft_invalid_delivery_state', self::code_of( static fn () => $history->deliveries( null, 'sent' ) ) );
	}

	/**
	 * Empties the plugin's tables, so a test can queue another delivery from scratch.
	 */
	private static function reset(): void {
		foreach ( Schema::tables_by_version() as $tables ) {
			foreach ( $tables as $table ) {
				self::wpdb()->query( (string) self::wpdb()->prepare( 'TRUNCATE TABLE %i', self::wpdb()->prefix . $table ) );
			}
		}
	}

	/**
	 * Changes only the plaintext credential column of a delivery.
	 *
	 * @param int      $delivery_id   Delivery ID.
	 * @param int|null $credential_id New value.
	 */
	private static function set_credential( int $delivery_id, ?int $credential_id ): void {
		$table = self::wpdb()->prefix . Schema::DELIVERIES;
		if ( null === $credential_id ) {
			self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET credential_id = NULL WHERE id = %d', $table, $delivery_id ) );

			return;
		}

		self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET credential_id = %d WHERE id = %d', $table, $credential_id, $delivery_id ) );
	}

	/**
	 * Asserts a delivery was blocked unsent with a code, its one attempt recorded as blocked.
	 *
	 * @param FakeTransport $transport Transport.
	 * @param int           $id        Delivery ID.
	 * @param string        $code      Expected code.
	 */
	private function assert_blocked( FakeTransport $transport, int $id, string $code ): void {
		self::assertSame( array(), $transport->requests, 'Nothing reaches the transport.' );
		self::assertSame( array( DeliveryRecord::BLOCKED, $code ), array( $this->reread( $id )->status, $this->reread( $id )->last_error_code ) );
		self::assertSame( array( array( 1, AttemptOutcome::BLOCKED, null, $code ) ), self::attempts( $id ) );
	}

	public function test_a_delivery_switched_to_another_active_credential_is_never_sent(): void {
		list( , $delivery ) = $this->queued_with_credential();
		$other              = $this->credentials->create( 'Other token', CredentialType::BEARER, array(), array( 'token' => 'synthetic-other' ), 1 );
		self::set_credential( $delivery->id, $other->id );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_credential_mismatch' );
	}

	public function test_a_delivery_whose_credential_column_was_cleared_is_never_sent(): void {
		list( , $delivery ) = $this->queued_with_credential();
		self::set_credential( $delivery->id, null );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_credential_mismatch' );
	}

	public function test_a_request_frozen_without_authentication_never_gains_a_credential(): void {
		list( , $delivery ) = $this->queued( self::flow() );
		$credential         = $this->credentials->create( 'Planted', CredentialType::BEARER, array(), array( 'token' => 'synthetic-planted' ), 1 );
		self::set_credential( $delivery->id, $credential->id );
		$transport = new FakeTransport();

		$this->worker( $transport )->run( $delivery->id );

		$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_credential_mismatch' );
	}

	public function test_a_malformed_frozen_request_is_blocked_unsent(): void {
		$changes = array(
			'method'             => 'TRACE',
			'timeout_seconds'    => 0,
			'headers'            => array( array( 'X-Index', "a\r\nHost: example.org" ) ),
			'idempotency_header' => '',
		);

		foreach ( $changes as $member => $value ) {
			self::reset();
			list( , $delivery ) = $this->queued( self::flow() );
			$request            = json_decode( $this->deliveries->request( $delivery ), true );
			self::assertIsArray( $request );
			$request[ $member ] = $value;
			$cipher             = $this->vault->encrypt( (string) wp_json_encode( $request ), DeliveryRepository::request_context( $delivery->uuid ) );
			self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET request_cipher = %s WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $cipher, $delivery->id ) );
			$transport = new FakeTransport();

			$this->worker( $transport )->run( $delivery->id );

			$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_request_unreadable' );
		}
	}

	public function test_a_frozen_request_with_object_shaped_headers_is_blocked_unsent(): void {
		$shapes = array( '{}', '{"0":["X-Index","1"]}', '[{"0":"X-Index","1":"1"}]' );

		foreach ( $shapes as $shape ) {
			self::reset();
			list( , $delivery ) = $this->queued( self::flow() );
			$request            = json_decode( $this->deliveries->request( $delivery ), true );
			self::assertIsArray( $request );
			$request['headers'] = '__HEADERS__';
			$json               = str_replace( '"__HEADERS__"', $shape, (string) wp_json_encode( $request ) );
			$cipher             = $this->vault->encrypt( $json, DeliveryRepository::request_context( $delivery->uuid ) );
			self::wpdb()->query( (string) self::wpdb()->prepare( 'UPDATE %i SET request_cipher = %s WHERE id = %d', self::wpdb()->prefix . Schema::DELIVERIES, $cipher, $delivery->id ) );
			$transport = new FakeTransport();

			$this->worker( $transport )->run( $delivery->id );

			$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_request_unreadable' );
		}
	}

	public function test_a_failed_claim_step_sends_nothing_and_keeps_nothing(): void {
		list( , $delivery ) = $this->queued( self::flow() );

		$steps = array(
			'/^START TRANSACTION/'           => 'webhook_craft_database_error',
			"/lease_token = '[0-9a-f]{64}'/" => 'webhook_craft_database_error',
			'/^SELECT attempt_count/'        => 'webhook_craft_database_error',
			'/^INSERT INTO .*attempts/'      => 'webhook_craft_database_error',
			'/^COMMIT/'                      => 'webhook_craft_commit_uncertain',
		);

		foreach ( $steps as $pattern => $code ) {
			foreach ( array( 'fails', 'reconnects' ) as $how ) {
				$connection = $this->connection( 'fails' === $how ? array( $pattern ) : array() );
				if ( 'reconnects' === $how ) {
					// The session is replaced just before the step, and wpdb replays it there.
					$connection->before = array( $pattern => array( $connection, 'reconnect' ) );
				}
				$transport = new FakeTransport();

				self::assertSame( $code, self::code_of( fn () => $this->worker( $transport, 0, true, $connection )->run( $delivery->id ) ), $pattern . ' ' . $how );
				self::assertSame( array(), $transport->requests, $pattern . ' ' . $how . ': no send before a confirmed claim.' );
				self::assertSame( array( DeliveryRecord::QUEUED, 0 ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->attempt_count ), $pattern . ' ' . $how );
				self::assertNull( self::value( Schema::DELIVERIES, 'lease_token', $delivery->id ), $pattern . ' ' . $how );
				self::assertSame( array(), self::attempts( $delivery->id ), $pattern . ' ' . $how . ': no attempt row is kept.' );
			}
		}

		$transport = new FakeTransport();
		$this->worker( $transport )->run( $delivery->id );
		self::assertCount( 1, $transport->requests, 'The delivery is still sent once the database recovers.' );
	}

	public function test_a_lost_final_write_is_never_resent(): void {
		$steps = array(
			'/^START TRANSACTION/' => 'webhook_craft_database_error',
			'/lease_token = NULL/' => 'webhook_craft_database_error',
			'/SET finished_at/'    => 'webhook_craft_database_error',
			'/^COMMIT/'            => 'webhook_craft_commit_uncertain',
		);

		foreach ( $steps as $pattern => $code ) {
			foreach ( array( 'fails', 'reconnects' ) as $how ) {
				self::reset();
				list( , $delivery ) = $this->queued( self::flow() );
				$connection         = $this->connection();
				$transport          = new FakeTransport();
				// The claim commits; the write after the send is the one that goes wrong.
				$transport->during = static function () use ( $connection, $pattern, $how ): void {
					if ( 'fails' === $how ) {
						$connection->fail = array( $pattern );

						return;
					}
					$connection->before = array( $pattern => array( $connection, 'reconnect' ) );
				};

				self::assertSame( $code, self::code_of( fn () => $this->worker( $transport, 0, true, $connection )->run( $delivery->id ) ), $pattern . ' ' . $how );
				self::assertCount( 1, $transport->requests, $pattern . ' ' . $how );

				// Nothing of the outcome was kept: the claim stands, its attempt open.
				$sending = $this->reread( $delivery->id );
				self::assertSame( array( DeliveryRecord::SENDING, 1 ), array( $sending->status, $sending->attempt_count ), $pattern . ' ' . $how );
				self::assertNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT finished_at FROM %i WHERE delivery_id = %d', self::wpdb()->prefix . Schema::ATTEMPTS, $delivery->id ) ), $pattern . ' ' . $how );

				// No later run resends it; the watchdog records it as unknown.
				$this->worker( $transport, 60 )->run( $delivery->id );
				self::assertSame( 1, self::queue( 121 )->expire_leases( 50 ), $pattern . ' ' . $how );
				$this->worker( $transport, 3600 )->run( $delivery->id );
				self::assertCount( 1, $transport->requests, $pattern . ' ' . $how . ': no automatic duplicate.' );
				self::assertSame( DeliveryRecord::UNKNOWN, $this->reread( $delivery->id )->status, $pattern . ' ' . $how );
				self::assertSame( array( array( 1, AttemptOutcome::LEASE_EXPIRED, null, 'webhook_craft_lease_expired' ) ), self::attempts( $delivery->id ), $pattern . ' ' . $how );
			}
		}
	}

	public function test_a_flow_disabled_after_the_claim_cancels_the_attempt_unsent(): void {
		list( $flow_id, $delivery ) = $this->queued( self::flow() );
		$connection                 = $this->connection();
		// The flow is disabled while the claim's transaction is open, after the worker's first check.
		$connection->before = array(
			'/^INSERT INTO .*attempts/' => function () use ( $flow_id ): void {
				$record = $this->flows->find( $flow_id );
				self::assertNotNull( $record );
				$this->lifecycle()->disable( $flow_id, $record->lock_version, 1 );
			},
		);

		$transport = new FakeTransport();
		$this->worker( $transport, 0, true, $connection )->run( $delivery->id );

		self::assertSame( array(), $transport->requests );
		self::assertSame( array( DeliveryRecord::CANCELLED, 'webhook_craft_flow_disabled' ), array( $this->reread( $delivery->id )->status, $this->reread( $delivery->id )->last_error_code ) );
		self::assertSame( array( array( 1, AttemptOutcome::CANCELLED, null, 'webhook_craft_flow_disabled' ) ), self::attempts( $delivery->id ) );
	}

	public function test_a_credential_revoked_after_the_claim_blocks_the_attempt_unsent(): void {
		list( $credential_id, $delivery ) = $this->queued_with_credential();
		$connection                       = $this->connection();
		$connection->before               = array(
			'/^INSERT INTO .*attempts/' => function () use ( $credential_id ): void {
				$this->credentials->revoke( $credential_id );
			},
		);

		$transport = new FakeTransport();
		$this->worker( $transport, 0, true, $connection )->run( $delivery->id );

		$this->assert_blocked( $transport, $delivery->id, 'webhook_craft_credential_unavailable' );
	}
}
