<?php
/**
 * Composition root.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use Throwable;
use WPVibes\WebhookCraft\Admin\AdminPage;
use WPVibes\WebhookCraft\Admin\SystemStatus;
use WPVibes\WebhookCraft\Application\Execution\DeliveryActions;
use WPVibes\WebhookCraft\Application\Execution\DeliveryWorker;
use WPVibes\WebhookCraft\Application\Execution\DispatchHealth;
use WPVibes\WebhookCraft\Application\Execution\EventDispatcher;
use WPVibes\WebhookCraft\Application\Execution\ResponseClassifier;
use WPVibes\WebhookCraft\Application\Execution\TestDelivery;
use WPVibes\WebhookCraft\Application\Execution\Watchdog;
use WPVibes\WebhookCraft\Application\Flow\CredentialReferences;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Maintenance\VaultResealJob;
use WPVibes\WebhookCraft\Application\Preview\PreviewFlow;
use WPVibes\WebhookCraft\Application\Settings\SendControl;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventSinkInterface;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Infrastructure\Http\SystemResolver;
use WPVibes\WebhookCraft\Infrastructure\Http\WordPressTransport;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryHistory;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryQueue;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\VaultRotation;
use WPVibes\WebhookCraft\Infrastructure\Queue\ActionSchedulerQueue;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\System\ResumeHold;
use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Rest\RestServices;
use WPVibes\WebhookCraft\Rest\Routes;

/**
 * Small composition root (ARCHITECTURE.md §2): constructs services with explicit
 * constructor injection and attaches them to WordPress hooks. Domain code never reaches
 * back into this class; there is no service locator.
 *
 * It applies pending schema migrations (after a plugin update that did not go through
 * activation), captures `wp.post.published` into the outbox once the schema is current, and
 * wires the read-only admin health screen. Through the bundled Action Scheduler it runs each
 * delivery attempt, the watchdog and key rotation in the background. Deliveries are sent only
 * while the send gate is open (D23, D26, ADR-0018): otherwise they are held, and the health
 * screen says why. WooCommerce and AI APIs are optional and only detected.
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
			global $wpdb;

			SiteOrigin::record_if_absent();

			$clock = new SystemClock();
			// A hold left unverified, for example by a migration that failed during activation,
			// is settled before anything can be sent.
			ResumeHold::settle( Migrator::CURRENT, new DeliveryQueue( $wpdb, $clock ) );

			$trigger = new PostPublished( $clock );
			$health  = new DispatchHealth();
			$trigger->subscribe( new DeferredSink( static fn (): EventSinkInterface => self::dispatcher( $trigger, $clock, $health ), $health ) );

			// The watchdog, and key rotation while a previous key is configured, are checked on
			// admin and cron requests only, so front-end pages pay nothing.
			add_action(
				'action_scheduler_init',
				static function () use ( $health ): void {
					if ( is_admin() || wp_doing_cron() ) {
						if ( ! ( new ActionSchedulerQueue() )->ensure_recurring( Watchdog::HOOK, Watchdog::INTERVAL ) ) {
							$health->record( 'webhook_craft_schedule_failed' );
						}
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
			add_action(
				Watchdog::HOOK,
				static function () use ( $clock, $health ): void {
					global $wpdb;

					( new Watchdog( new DeliveryQueue( $wpdb, $clock ), new ActionSchedulerQueue(), $health, SiteSendGate::from_wordpress() ) )->run();
				}
			);
			add_action(
				DeliveryWorker::HOOK,
				static function ( $delivery_id = null ) use ( $clock, $health, $version ): void {
					if ( ! is_int( $delivery_id ) || $delivery_id < 1 ) {
						return;
					}

					try {
						self::worker( $clock, $health, $version )->run( $delivery_id );
					} catch ( Throwable $e ) {
						// Only a stable code is kept; the lease expires and the watchdog decides.
						$message = $e->getMessage();
						$health->record( 1 === preg_match( '/^webhook_craft_[a-z0-9_]+\z/', $message ) ? $message : 'webhook_craft_worker_failed' );
					}
				}
			);
		}

		// The REST API answers 503 until the schema is current (ADR-0019).
		( new Routes( static fn (): ?RestServices => Migrator::CURRENT === self::migrator()->status() ? self::rest_services() : null ) )->register();

		if ( is_admin() ) {
			$outbound = Migrator::CURRENT === $migrator->status() ? ( SiteSendGate::from_wordpress()->reason() ?? 'allowed' ) : 'webhook_craft_schema_not_current';
			( new AdminPage( $plugin_file, new SystemStatus( $version, $migrator->status(), $outbound ) ) )->register();
		}
	}

	/**
	 * The delivery worker, with the WordPress transport and the site's send gate.
	 *
	 * @param ClockInterface $clock   Clock.
	 * @param DispatchHealth $health  Health record.
	 * @param string         $version Plugin version, for the user agent.
	 */
	private static function worker( ClockInterface $clock, DispatchHealth $health, string $version ): DeliveryWorker {
		global $wpdb;

		$vault = new Vault( MasterKeyring::from_environment() );

		return new DeliveryWorker(
			new DeliveryRepository( $wpdb, $vault, $clock ),
			new DeliveryQueue( $wpdb, $clock ),
			new FlowRepository( $wpdb, $vault, $clock ),
			new CredentialRepository( $wpdb, $vault, $clock ),
			new WordPressTransport( new SystemResolver(), 'Webhook-Craft/' . $version ),
			SiteSendGate::from_wordpress(),
			new ResponseClassifier(),
			new ActionSchedulerQueue(),
			$clock,
			$health
		);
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
			wp_timezone(),
			FlowRepository::FLOW_PAGE_SIZE,
			// A held site schedules nothing; the watchdog schedules due deliveries once the
			// gate opens.
			SiteSendGate::from_wordpress()->allows() ? new ActionSchedulerQueue() : null
		);
	}

	/**
	 * The services behind the REST API.
	 *
	 * @param Vault|null $vault    Vault; the configured master key's by default. The
	 *                             integration suite passes one over a synthetic key.
	 * @param \wpdb|null $database Database; the site's by default. The integration suite
	 *                             passes one that injects failures.
	 */
	public static function rest_services( ?Vault $vault = null, ?\wpdb $database = null ): RestServices {
		global $wpdb;

		$database ??= $wpdb;
		$vault    ??= new Vault( MasterKeyring::from_environment() );

		$clock       = new SystemClock();
		$trigger     = new PostPublished( $clock );
		$catalog     = BuiltinCatalog::create( $trigger );
		$flows       = new FlowRepository( $database, $vault, $clock );
		$credentials = new CredentialRepository( $database, $vault, $clock );
		$queue       = new DeliveryQueue( $database, $clock );
		$deliveries  = new DeliveryRepository( $database, $vault, $clock );
		// A held site schedules nothing; the watchdog schedules due deliveries once the gate opens.
		$scheduler = SiteSendGate::from_wordpress()->allows() ? new ActionSchedulerQueue() : null;
		// A synthetic sample gets a catalog whose post provider answers from the sample.
		$catalog_for = static fn ( SampleReference $sample ): EngineCatalog => null === $sample->fixture_id ? $catalog : BuiltinCatalog::create( $trigger, array( 'post' => PostSamples::fields( $sample->fixture_id ) ?? array() ) );

		return new RestServices(
			$flows,
			new FlowLifecycle( $flows, $credentials, $catalog, $vault ),
			$catalog,
			new PreviewFlow(
				$catalog_for,
				array( PostPublished::ID => $trigger ),
				$clock,
				get_locale(),
				wp_timezone()
			),
			array( PostPublished::ID => PostSamples::labels() ),
			$credentials,
			new CredentialReferences( $flows ),
			$queue,
			new SendControl( $queue ),
			new VaultRotation( $database, $vault ),
			$deliveries,
			new DeliveryHistory( $database ),
			new DeliveryActions( $deliveries, $queue, $flows, $credentials, $clock, $scheduler ),
			new TestDelivery( $catalog_for, array( PostPublished::ID => $trigger ), $flows, $credentials, $deliveries, $clock, get_locale(), wp_timezone(), $scheduler )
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
