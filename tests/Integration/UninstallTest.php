<?php
/**
 * Uninstall: data kept by default, only the plugin's own data removed with the opt-in.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Execution\SchedulerInterface;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Bootstrap\Uninstaller;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Migrator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\System\GlobalPause;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * ADR-0027, on a real site. Each test that uninstalls leaves the schema to the next test's
 * set-up, which migrates again, and grants the default capabilities back.
 */
final class UninstallTest extends IntegrationTestCase {

	private const OTHER_HOOK = 'another_plugin_nightly_task';

	private const OTHER_GROUP = 'another-plugin';

	private const OTHER_OPTION = 'another_plugin_setting';

	/**
	 * A user given one of the plugin's capabilities directly.
	 *
	 * @var int
	 */
	private int $user = 0;

	protected function setUp(): void {
		parent::setUp();

		( new FlowRepository( self::wpdb(), self::vault(), new FixedClock() ) )->create( 'Kept or removed', 1 );
		update_option( GlobalPause::OPTION, '1' );
		update_option( self::OTHER_OPTION, 'theirs' );

		$user = wp_insert_user(
			array(
				'user_login' => 'uninstall-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'editor',
			)
		);
		self::assertIsInt( $user );
		$this->user = $user;
		( new \WP_User( $user ) )->add_cap( Capabilities::VIEW_LOGS );

		self::assertTrue( function_exists( 'as_schedule_single_action' ) );
		as_unschedule_all_actions( '', array(), SchedulerInterface::GROUP );
		as_unschedule_all_actions( self::OTHER_HOOK, array(), self::OTHER_GROUP );
		self::assertGreaterThan( 0, as_schedule_single_action( time() + 3600, 'webhook_craft_watchdog', array(), SchedulerInterface::GROUP ) );
		self::assertGreaterThan( 0, as_schedule_single_action( time() + 3600, self::OTHER_HOOK, array( 7 ), self::OTHER_GROUP ) );
	}

	protected function tearDown(): void {
		as_unschedule_all_actions( self::OTHER_HOOK, array(), self::OTHER_GROUP );
		as_unschedule_all_actions( '', array(), SchedulerInterface::GROUP );
		delete_option( self::OTHER_OPTION );
		delete_option( GlobalPause::OPTION );
		delete_option( DataSettings::UNINSTALL_OPTION );
		if ( $this->user > 0 ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->user );
		}
		Capabilities::grant_defaults();
		parent::tearDown();
	}

	/**
	 * The plugin's tables that exist.
	 *
	 * @return list<string>
	 */
	private static function tables(): array {
		$found = array();
		foreach ( array_merge( ...array_values( Schema::tables_by_version() ) ) as $table ) {
			if ( null !== self::wpdb()->get_var( self::wpdb()->prepare( 'SHOW TABLES LIKE %s', self::wpdb()->esc_like( self::wpdb()->prefix . $table ) ) ) ) {
				$found[] = $table;
			}
		}

		return $found;
	}

	public function test_without_the_opt_in_everything_is_kept(): void {
		self::assertFalse( Uninstaller::site() );

		self::assertCount( 9, self::tables(), 'All nine tables, the reveal and agent audits and the AI request log included.' );
		self::assertSame( 1, (int) self::wpdb()->get_var( self::wpdb()->prepare( 'SELECT COUNT(*) FROM %i', self::wpdb()->prefix . Schema::FLOWS ) ) );
		self::assertSame( '1', get_option( GlobalPause::OPTION ) );
		self::assertSame( (string) Schema::VERSION, (string) get_option( Migrator::VERSION_OPTION ) );
		self::assertTrue( get_role( 'administrator' )?->has_cap( Capabilities::MANAGE_SETTINGS ) );
		self::assertTrue( ( new \WP_User( $this->user ) )->has_cap( Capabilities::VIEW_LOGS ) );
		self::assertTrue( as_has_scheduled_action( 'webhook_craft_watchdog', array(), SchedulerInterface::GROUP ) );
	}

	public function test_with_the_opt_in_only_the_plugins_own_data_is_removed(): void {
		DataSettings::save( null, true );

		self::assertTrue( Uninstaller::site() );

		self::assertSame( array(), self::tables() );
		foreach ( Uninstaller::OPTIONS as $option ) {
			self::assertFalse( get_option( $option ), $option );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( Capabilities::all() as $capability ) {
				self::assertFalse( $role->has_cap( $capability ), $role->name . ' ' . $capability );
			}
		}
		$user = new \WP_User( $this->user );
		self::assertSame( array(), array_values( array_filter( array_keys( $user->caps ), static fn ( $cap ): bool => str_starts_with( (string) $cap, 'webhook_craft_' ) ) ) );
		self::assertTrue( $user->has_cap( 'edit_posts' ), 'The user keeps their role.' );
		self::assertFalse( as_has_scheduled_action( 'webhook_craft_watchdog', array(), SchedulerInterface::GROUP ) );

		self::assertTrue( as_has_scheduled_action( self::OTHER_HOOK, array( 7 ), self::OTHER_GROUP ), 'Another plugin’s action is kept.' );
		self::assertSame( 'theirs', get_option( self::OTHER_OPTION ), 'Another plugin’s option is kept.' );
		self::assertNotNull( self::wpdb()->get_var( self::wpdb()->prepare( 'SHOW TABLES LIKE %s', self::wpdb()->esc_like( self::wpdb()->posts ) ) ) );
	}

	public function test_every_option_the_plugin_writes_is_listed(): void {
		$source = '';
		$files  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$source .= (string) file_get_contents( $file->getPathname() );
			}
		}

		preg_match_all( "/OPTION\\s*=\\s*'(webhook_craft_[a-z_]+)'/", $source, $declared );
		$declared = array_values( array_unique( $declared[1] ) );
		sort( $declared );
		$listed = Uninstaller::OPTIONS;
		sort( $listed );

		self::assertSame( $declared, $listed, 'An option constant the uninstaller does not remove.' );
	}
}
