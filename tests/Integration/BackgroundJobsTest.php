<?php
/**
 * Integration tests for background jobs.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Execution\DeliveryWorker;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Application\Maintenance\AgentPurgeJob;
use WPVibes\WebhookCraft\Application\Maintenance\VaultResealJob;
use WPVibes\WebhookCraft\Bootstrap\Lifecycle;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\RecordingScheduler;

/**
 * The bundled Action Scheduler as the plugin uses it, and key rotation in background
 * batches (ADR-0017; decisions D12, D24).
 */
final class BackgroundJobsTest extends IntegrationTestCase {

	/**
	 * Hooks whose actions are removed around each test.
	 */
	private const HOOKS = array( DeliveryWorker::HOOK, Watchdog::HOOK, VaultResealJob::HOOK, AgentPurgeJob::HOOK );

	/**
	 * Another plugin's hook.
	 */
	private const OTHER_HOOK = 'another_plugin_nightly_task';

	protected function setUp(): void {
		parent::setUp();
		self::unschedule();
		delete_option( VaultResealJob::CURSOR_OPTION );
		delete_option( VaultResealJob::COMPLETE_OPTION );
		delete_option( DispatchHealth::OPTION );
	}

	protected function tearDown(): void {
		self::unschedule();
		as_unschedule_all_actions( self::OTHER_HOOK );
		delete_option( VaultResealJob::CURSOR_OPTION );
		delete_option( VaultResealJob::COMPLETE_OPTION );
		parent::tearDown();
	}

	/**
	 * Removes the plugin's pending actions.
	 */
	private static function unschedule(): void {
		foreach ( self::HOOKS as $hook ) {
			// By hook alone: every action of the hook, whatever its arguments.
			as_unschedule_all_actions( $hook );
		}
	}

	public function test_action_scheduler_is_loaded_and_initialised(): void {
		self::assertGreaterThan( 0, did_action( 'action_scheduler_init' ) );
		self::assertTrue( function_exists( 'as_schedule_single_action' ) );
	}

	public function test_a_delivery_job_carries_only_its_id(): void {
		$queue = new ActionSchedulerQueue();

		self::assertTrue( $queue->schedule_delivery( 41, time() + 60 ) );
		self::assertTrue( as_has_scheduled_action( DeliveryWorker::HOOK, array( 41 ), SchedulerInterface::GROUP ) );
		self::assertFalse( $queue->schedule_delivery( 0, time() ), 'No job for an impossible ID.' );
	}

	public function test_a_job_asked_to_run_soon_waits_once(): void {
		$queue = new ActionSchedulerQueue();

		self::assertTrue( $queue->ensure_soon( AgentPurgeJob::HOOK ) );
		self::assertTrue( $queue->ensure_soon( AgentPurgeJob::HOOK ), 'A job already waiting is enough.' );
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => AgentPurgeJob::HOOK,
				'group'    => SchedulerInterface::GROUP,
				'status'   => 'pending',
				'per_page' => 10,
			),
			'ids'
		);
		self::assertCount( 1, $pending );
		// An async action has no date: Action Scheduler runs it at its next opportunity.
		$next = as_next_scheduled_action( AgentPurgeJob::HOOK, array(), SchedulerInterface::GROUP );
		self::assertTrue( true === $next || ( is_int( $next ) && $next <= time() ), 'It runs as soon as possible.' );
	}

	public function test_a_recurring_job_exists_once_and_can_be_removed(): void {
		$queue = new ActionSchedulerQueue();

		self::assertTrue( $queue->ensure_recurring( Watchdog::HOOK, Watchdog::INTERVAL ) );
		self::assertTrue( $queue->ensure_recurring( Watchdog::HOOK, Watchdog::INTERVAL ) );
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => Watchdog::HOOK,
				'group'    => SchedulerInterface::GROUP,
				'status'   => 'pending',
				'per_page' => 10,
			),
			'ids'
		);
		self::assertCount( 1, $pending );

		self::assertTrue( $queue->cancel_recurring( Watchdog::HOOK ) );
		self::assertFalse( as_has_scheduled_action( Watchdog::HOOK, array(), SchedulerInterface::GROUP ) );
	}

	public function test_rotation_runs_in_batches_until_nothing_is_pending(): void {
		$old_key = self::key();
		$new_key = self::key();
		$old     = new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() );
		foreach ( array( 'One', 'Two', 'Three' ) as $name ) {
			$old->create( $name, CredentialType::BEARER, array(), array( 'token' => 'synthetic-' . $name ), 1 );
		}

		$keyring   = new MasterKeyring( $new_key, $old_key );
		$scheduler = new RecordingScheduler();
		$job       = new VaultResealJob( new VaultRotation( self::wpdb(), new Vault( $keyring ) ), $keyring, $scheduler, new DispatchHealth() );

		$job->sync();
		self::assertSame( array( VaultResealJob::HOOK => VaultResealJob::INTERVAL ), $scheduler->recurring );

		$batch = $job->run();
		self::assertNotNull( $batch );
		self::assertSame( array( 3, 0, 0, true ), array( $batch['resealed'], $batch['failed'], $batch['skipped'], $batch['complete'] ) );
		self::assertSame( array(), $scheduler->recurring, 'Nothing is pending, so the job removes itself.' );
		self::assertFalse( get_option( VaultResealJob::CURSOR_OPTION ) );

		$after = new CredentialRepository( self::wpdb(), self::vault( $new_key ), new FixedClock() );
		$one   = $after->find_by_uuid( (string) self::column( Schema::CREDENTIALS, 'uuid' )[0] );
		self::assertNotNull( $one );
		self::assertSame( 'synthetic-' . $one->name, $after->secret( $one )['token'], 'Readable without the old key.' );
	}

	public function test_rotation_does_not_run_without_a_previous_key(): void {
		$keyring                                      = new MasterKeyring( self::key() );
		$scheduler                                    = new RecordingScheduler();
		$scheduler->recurring[ VaultResealJob::HOOK ] = VaultResealJob::INTERVAL;
		$job = new VaultResealJob( new VaultRotation( self::wpdb(), new Vault( $keyring ) ), $keyring, $scheduler, new DispatchHealth() );

		$job->sync();
		self::assertSame( array(), $scheduler->recurring );
		self::assertNull( $job->run() );
	}

	/**
	 * A reseal job over a rotating keyring.
	 *
	 * @param MasterKeyring      $keyring   Keys.
	 * @param RecordingScheduler $scheduler Scheduler.
	 */
	private static function job( MasterKeyring $keyring, RecordingScheduler $scheduler ): VaultResealJob {
		return new VaultResealJob( new VaultRotation( self::wpdb(), new Vault( $keyring ) ), $keyring, $scheduler, new DispatchHealth() );
	}

	/**
	 * Whether a pending action exists for a hook, whatever its arguments.
	 *
	 * @param string $hook Hook.
	 */
	private static function pending( string $hook ): bool {
		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
	}

	public function test_deactivation_cancels_only_the_plugins_own_actions(): void {
		$queue = new ActionSchedulerQueue();
		self::assertTrue( $queue->ensure_recurring( VaultResealJob::HOOK, VaultResealJob::INTERVAL ) );
		self::assertTrue( $queue->ensure_recurring( Watchdog::HOOK, Watchdog::INTERVAL ) );
		self::assertTrue( $queue->schedule_delivery( 41, time() + 60 ) );
		self::assertGreaterThan( 0, as_schedule_single_action( time() + 60, self::OTHER_HOOK, array( 7 ), 'another-plugin' ) );

		Lifecycle::deactivate();

		foreach ( self::HOOKS as $hook ) {
			self::assertFalse( self::pending( $hook ), $hook );
		}
		self::assertTrue( as_has_scheduled_action( self::OTHER_HOOK, array( 7 ), 'another-plugin' ), 'Another plugin’s action is kept.' );
		self::assertNull( DispatchHealth::read()['last_code'] );
	}

	public function test_a_record_that_cannot_be_resealed_is_reported_and_stays_pending(): void {
		$old_key = self::key();
		( new CredentialRepository( self::wpdb(), self::vault(), new FixedClock() ) )->create( 'Lost key', CredentialType::BEARER, array(), array( 'token' => 'synthetic-lost' ), 1 );
		( new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() ) )->create( 'Old key', CredentialType::BEARER, array(), array( 'token' => 'synthetic-old' ), 1 );

		$keyring   = new MasterKeyring( self::key(), $old_key );
		$scheduler = new RecordingScheduler();
		$job       = self::job( $keyring, $scheduler );
		$job->sync();

		$batch = $job->run();
		self::assertNotNull( $batch );
		self::assertSame( array( 1, 1, true ), array( $batch['resealed'], $batch['failed'], $batch['complete'] ) );
		self::assertSame( 'webhook_craft_reseal_record_failed', DispatchHealth::read()['last_code'] );
		self::assertSame( array( VaultResealJob::HOOK => VaultResealJob::INTERVAL ), $scheduler->recurring, 'The rotation is not complete, so the job stays.' );
		self::assertFalse( get_option( VaultResealJob::COMPLETE_OPTION ) );
		self::assertSame( 1, ( ( new VaultRotation( self::wpdb(), new Vault( $keyring ) ) )->pending() ?? array() )['credential_secrets'] );

		$again = $job->run();
		self::assertNotNull( $again );
		self::assertSame( 1, $again['failed'], 'The next scan retries it.' );
		self::assertSame( 2, DispatchHealth::read()['failures'] );
	}

	public function test_a_job_that_cannot_be_scheduled_or_removed_is_reported(): void {
		$scheduler = new RecordingScheduler( false );

		self::job( new MasterKeyring( self::key(), self::key() ), $scheduler )->sync();
		self::assertSame( 'webhook_craft_schedule_failed', DispatchHealth::read()['last_code'] );

		self::job( new MasterKeyring( self::key() ), $scheduler )->sync();
		self::assertSame( array( 2, 'webhook_craft_unschedule_failed' ), array( DispatchHealth::read()['failures'], DispatchHealth::read()['last_code'] ) );
	}

	public function test_a_completed_rotation_is_not_scheduled_again(): void {
		$old_key = self::key();
		$new_key = self::key();
		( new CredentialRepository( self::wpdb(), self::vault( $old_key ), new FixedClock() ) )->create( 'One', CredentialType::BEARER, array(), array( 'token' => 'synthetic-one' ), 1 );

		$scheduler = new RecordingScheduler();
		$job       = self::job( new MasterKeyring( $new_key, $old_key ), $scheduler );

		$job->sync();
		self::assertNotNull( $job->run() );
		self::assertSame( array(), $scheduler->recurring );

		$job->sync();
		self::assertSame( array(), $scheduler->recurring, 'The previous key is still configured, but its rotation is done.' );
		self::assertNull( $job->run() );

		// A new key pair is a new rotation.
		$next = self::job( new MasterKeyring( self::key(), $new_key ), $scheduler );
		$next->sync();
		self::assertSame( array( VaultResealJob::HOOK => VaultResealJob::INTERVAL ), $scheduler->recurring );
		self::assertNotNull( $next->run() );
		self::assertSame( array(), $scheduler->recurring );

		// Once the previous key is removed, the same pair configured again resumes too.
		self::job( new MasterKeyring( $new_key ), $scheduler )->sync();
		self::assertFalse( get_option( VaultResealJob::COMPLETE_OPTION ) );
		self::job( new MasterKeyring( $new_key, $old_key ), $scheduler )->sync();
		self::assertSame( array( VaultResealJob::HOOK => VaultResealJob::INTERVAL ), $scheduler->recurring );
		self::assertNull( DispatchHealth::read()['last_code'] );
	}
}
