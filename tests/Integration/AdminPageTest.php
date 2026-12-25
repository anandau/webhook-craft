<?php
/**
 * Integration tests for the admin page.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Admin\AdminPage;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Admin\SystemStatus;
use WPVibes\WebhookCraft\Integrations\Ai\AiAvailability;

/**
 * The admin screen's boot data (ARCHITECTURE.md §5): the REST root, a REST nonce and the
 * user's plugin capabilities; the status snapshot only for users who manage settings.
 */
final class AdminPageTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		Capabilities::grant_defaults();
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A new user with a role and extra capabilities.
	 *
	 * @param string   $role         Role.
	 * @param string[] $capabilities Capabilities added.
	 * @throws \RuntimeException When the user cannot be created.
	 * @phpstan-param list<string> $capabilities
	 */
	private static function user( string $role, array $capabilities = array() ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'wc_admin_page_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		if ( ! is_int( $id ) ) {
			throw new \RuntimeException( 'Creating a test user failed.' );
		}

		$user = new \WP_User( $id );
		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
		}

		return $id;
	}

	private static function page(): AdminPage {
		return new AdminPage( dirname( __DIR__, 2 ) . '/webhook-craft.php', new SystemStatus( '0.1.0', 'current', 'allowed' ) );
	}

	public function test_an_administrator_gets_the_rest_root_a_nonce_every_capability_and_the_status(): void {
		wp_set_current_user( self::user( 'administrator' ) );

		$boot = self::page()->boot();

		self::assertSame( rest_url( 'webhook-craft/v1/' ), $boot['restRoot'] );
		self::assertIsString( $boot['nonce'] );
		self::assertSame( 1, wp_verify_nonce( $boot['nonce'], 'wp_rest' ) );
		self::assertSame( admin_url( 'admin.php?page=webhook-craft' ), $boot['adminUrl'] );
		self::assertSame(
			array(
				'manageFlows'       => true,
				'manageCredentials' => true,
				'viewLogs'          => true,
				'sendTests'         => true,
				'replay'            => true,
				'manageSettings'    => true,
				'viewSensitive'     => true,
			),
			$boot['capabilities']
		);
		self::assertSame( '0.1.0', $boot['pluginVersion'] );
		self::assertSame( 'allowed', $boot['outboundDelivery'] );
		self::assertSame( AiAvailability::summary(), $boot['aiAssistant'], 'The AI assistant as its route would see it.' );
	}

	public function test_the_boot_data_names_the_site_timezone_and_the_user_language(): void {
		wp_set_current_user( self::user( 'editor', array( Capabilities::VIEW_LOGS ) ) );
		$timezone = get_option( 'timezone_string' );
		$offset   = get_option( 'gmt_offset' );

		update_option( 'timezone_string', 'Asia/Kolkata' );
		$boot = self::page()->boot();
		self::assertSame( 'Asia/Kolkata', $boot['timeZone'] );
		self::assertSame( get_user_locale(), $boot['locale'] );

		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		self::assertSame( '+05:30', self::page()->boot()['timeZone'], 'A fixed offset is sent as the offset.' );

		update_option( 'timezone_string', $timezone );
		update_option( 'gmt_offset', $offset );
	}

	public function test_a_flow_manager_without_settings_gets_no_status_snapshot(): void {
		wp_set_current_user( self::user( 'editor', array( Capabilities::MANAGE_FLOWS ) ) );

		$boot = self::page()->boot();

		self::assertArrayNotHasKey( 'pluginVersion', $boot );
		self::assertArrayNotHasKey( 'masterKey', $boot );
		self::assertArrayNotHasKey( 'outboundDelivery', $boot );
		self::assertIsArray( $boot['capabilities'] );
		self::assertTrue( $boot['capabilities']['manageFlows'] );
		self::assertFalse( $boot['capabilities']['manageSettings'] );
		self::assertFalse( $boot['capabilities']['viewSensitive'] );
		self::assertNull( $boot['aiAssistant'], 'The AI assistant needs both managing flows and managing settings.' );
	}

	public function test_the_menu_badge_counts_recent_problems_for_log_readers_only(): void {
		delete_transient( AdminPage::BADGE_TRANSIENT );
		$calls = 0;
		$page  = new AdminPage(
			dirname( __DIR__, 2 ) . '/webhook-craft.php',
			new SystemStatus( '0.1.0', 'current', 'allowed' ),
			static function () use ( &$calls ): int {
				++$calls;
				return 3;
			}
		);

		wp_set_current_user( self::user( 'editor', array( Capabilities::MANAGE_FLOWS ) ) );
		self::assertSame( 0, $page->badge_count(), 'Not shown without the logs capability.' );
		self::assertSame( 0, $calls, 'Not even counted.' );

		wp_set_current_user( self::user( 'administrator' ) );
		self::assertSame( 3, $page->badge_count() );
		self::assertSame( 3, $page->badge_count(), 'Kept for a while.' );
		self::assertSame( 1, $calls, 'Counted once.' );

		delete_transient( AdminPage::BADGE_TRANSIENT );
		self::assertSame( 0, self::page()->badge_count(), 'No counter, no badge.' );
	}

	public function test_the_menu_badge_count_stays_cached_across_requests_for_zero_and_more(): void {
		wp_set_current_user( self::user( 'administrator' ) );

		foreach ( array( 0, 4 ) as $problems ) {
			delete_transient( AdminPage::BADGE_TRANSIENT );
			$calls = 0;
			$page  = new AdminPage(
				dirname( __DIR__, 2 ) . '/webhook-craft.php',
				new SystemStatus( '0.1.0', 'current', 'allowed' ),
				static function () use ( &$calls, $problems ): int {
					++$calls;
					return $problems;
				}
			);

			self::assertSame( $problems, $page->badge_count() );
			// A later request reads the transient from the options table, not this request's
			// memory: there a stored scalar would come back as a string.
			wp_cache_flush();
			self::assertSame( $problems, $page->badge_count(), "Read back from the database ($problems)." );
			wp_cache_flush();
			self::assertSame( $problems, $page->badge_count() );
			self::assertSame( 1, $calls, "Counted once until the cache expires ($problems)." );
		}
		delete_transient( AdminPage::BADGE_TRANSIENT );
	}

	public function test_the_menu_opens_for_users_with_a_screen_capability_only(): void {
		foreach (
			array(
				array( 'administrator', array(), true ),
				array( 'editor', array( Capabilities::MANAGE_FLOWS ), true ),
				array( 'editor', array( Capabilities::MANAGE_SETTINGS ), true ),
				array( 'editor', array( Capabilities::VIEW_LOGS ), true ),
				array( 'editor', array( Capabilities::MANAGE_CREDENTIALS ), true ),
				// Capabilities that act only from other screens do not open it on their own.
				array( 'editor', array( Capabilities::REPLAY ), false ),
				array( 'editor', array( Capabilities::SEND_TESTS ), false ),
				array( 'editor', array( Capabilities::VIEW_SENSITIVE ), false ),
				array( 'subscriber', array(), false ),
			) as list( $role, $capabilities, $expected )
		) {
			wp_set_current_user( self::user( $role, $capabilities ) );

			// WordPress shows the menu entry, and opens the page, only to users with this capability.
			$capability = AdminPage::menu_capability();
			self::assertContains( $capability, array( Capabilities::MANAGE_FLOWS, Capabilities::MANAGE_SETTINGS, Capabilities::VIEW_LOGS, Capabilities::MANAGE_CREDENTIALS ) );
			self::assertSame( $expected, current_user_can( $capability ), $role . ' ' . implode( ',', $capabilities ) );
		}
	}
}
