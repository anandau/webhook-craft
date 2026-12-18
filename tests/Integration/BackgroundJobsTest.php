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
use WPVibes\WebhookCraft\Application\Maintenance\VaultResealJob;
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
	private const HOOKS = array( DeliveryWorker::HOOK, Watchdog::HOOK, VaultResealJob::HOOK );

	protected function setUp(): void {
		parent::setUp();
		self::unschedule();
		delete_option( VaultResealJob::CURSOR_OPTION );
		delete_option( DispatchHealth::OPTION );
	}

	protected function tearDown(): void {
		self::unschedule();
		delete_option( VaultResealJob::CURSOR_OPTION );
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
}
