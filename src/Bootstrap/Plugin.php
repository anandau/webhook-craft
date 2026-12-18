<?php
/**
 * Composition root.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Admin\AdminPage;
use WPVibes\WebhookCraft\Admin\SystemStatus;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Application\Maintenance\VaultResealJob;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;

/**
 * Small composition root (ARCHITECTURE.md §2): constructs services with explicit
 * constructor injection and attaches them to WordPress hooks. Domain code never reaches
 * back into this class; there is no service locator.
 *
 * It applies pending schema migrations (after a plugin update that did not go through
 * activation), captures `wp.post.published` into the outbox once the schema is current, and
 * wires the read-only admin health screen. Key rotation runs in background batches through
 * the bundled Action Scheduler. It sends nothing and schedules no delivery yet: the worker and
 * its transport are wired in checkpoint 2D (decision D22). WooCommerce and AI APIs are
 * optional and only detected.
 */
final class Plugin {

	/**
	 * Whether boot already ran in this request.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Boots the plugin once per request.
	 *
	 * @param string $plugin_file Absolute path of the main plugin file.
	 * @param string $version     Plugin version.
	 */
	public static function boot( string $plugin_file, string $version ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action(
			'init',
			static function () use ( $plugin_file ): void {
				load_plugin_textdomain( 'webhook-craft', false, dirname( plugin_basename( $plugin_file ) ) . '/languages' );
			}
		);

		$migrator = self::migrator();
		if ( Migrator::PENDING === $migrator->status() ) {
			$migrator->migrate();
		}

		// Events are captured only on a current schema; the outbox does not exist before it.
		if ( Migrator::CURRENT === $migrator->status() ) {
			$clock   = new SystemClock();
			$trigger = new PostPublished( $clock );
			$health  = new DispatchHealth();
			$trigger->subscribe( new DeferredSink( static fn (): EventSinkInterface => self::dispatcher( $trigger, $clock, $health ), $health ) );

			// Key rotation runs in background batches while a previous key is configured. The
			// job is checked on admin and cron requests only, so front-end pages pay nothing.
			add_action(
				'action_scheduler_init',
				static function () use ( $health ): void {
					if ( is_admin() || wp_doing_cron() ) {
						self::reseal_job( $health )->sync();
					}
				}
			);
			add_action(
				VaultResealJob::HOOK,
				static function () use ( $health ): void {
					self::reseal_job( $health )->run();
				}
			);
		}

		if ( is_admin() ) {
			( new AdminPage( $plugin_file, new SystemStatus( $version, $migrator->status() ) ) )->register();
		}
	}

	/**
	 * The background re-encryption job.
	 *
	 * @param DispatchHealth $health Health record.
	 */
	private static function reseal_job( DispatchHealth $health ): VaultResealJob {
		global $wpdb;

		$keyring = MasterKeyring::from_environment();

		return new VaultResealJob( new VaultRotation( $wpdb, new Vault( $keyring ) ), $keyring, new ActionSchedulerQueue(), $health );
	}

	/**
	 * The event dispatcher over the built-in catalog.
	 *
	 * @param PostPublished  $post_published The post published trigger.
	 * @param ClockInterface $clock          Clock.
	 * @param DispatchHealth $health         Failure record.
	 */
	private static function dispatcher( PostPublished $post_published, ClockInterface $clock, DispatchHealth $health ): EventDispatcher {
		global $wpdb;

		$vault = new Vault( MasterKeyring::from_environment() );

		return new EventDispatcher(
			new FlowRepository( $wpdb, $vault, $clock ),
			new CredentialRepository( $wpdb, $vault, $clock ),
			new DeliveryRepository( $wpdb, $vault, $clock ),
			new FlowCompiler( BuiltinCatalog::create( $post_published ) ),
			array( PostPublished::ID => $post_published ),
			$clock,
			$health,
			(string) get_current_blog_id(),
			get_locale(),
			wp_timezone()
		);
	}

	/**
	 * The schema migrator for the current site.
	 */
	public static function migrator(): Migrator {
		global $wpdb;

		return new Migrator( $wpdb );
	}
}
