<?php
/**
 * Integration tests for the send gate and the site origin.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Infrastructure\System\SiteOrigin;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;

/**
 * The gate as WordPress configures it, and the recorded origin that detects clones and
 * moves (ARCHITECTURE.md §12, §15; decisions D23, D27; ADR-0018).
 */
final class SendGateTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		delete_option( SiteOrigin::OPTION );
	}

	protected function tearDown(): void {
		delete_option( SiteOrigin::OPTION );
		SiteOrigin::record_if_absent();
		parent::tearDown();
	}

	/**
	 * A gate that would send but for the proxy check, over a fake environment.
	 *
	 * @param array<string, string> $environment Environment variables.
	 */
	private static function production_gate( array $environment ): SiteSendGate {
		$proxy = SiteSendGate::proxy_configured( static fn ( string $name ): string|false => $environment[ $name ] ?? false );

		return new SiteSendGate( 'production', true, 'shop.example.com', 'shop.example.com', false, true, $proxy );
	}

	public function test_a_clear_environment_has_no_proxy(): void {
		self::assertNull( self::production_gate( array() )->reason() );
		self::assertNull( self::production_gate( array( 'http_proxy' => 'http://proxy.example.com:3128' ) )->reason(), 'cURL uses http_proxy only for plain HTTP, which is never sent.' );
		self::assertNull( self::production_gate( array( 'HTTPS_PROXY' => '   ' ) )->reason(), 'Blank is unset.' );
	}

	public function test_a_proxy_in_the_environment_cURL_reads_holds_deliveries(): void {
		foreach ( SiteSendGate::PROXY_VARIABLES as $name ) {
			self::assertSame( 'webhook_craft_proxy_configured', self::production_gate( array( $name => 'http://proxy.example.com:3128' ) )->reason(), $name );
		}

		self::assertSame( array( 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY' ), SiteSendGate::PROXY_VARIABLES, 'Both cases of both variables.' );
	}

	public function test_wordpress_proxy_constants_are_checked_before_the_environment(): void {
		/**
		 * An environment without proxy variables.
		 *
		 * @var array<string, string> $environment
		 */
		$environment = array( 'PATH' => '/usr/bin' );
		$asked       = array();
		$read        = static function ( string $name ) use ( $environment, &$asked ): string|false {
			$asked[] = $name;

			return $environment[ $name ] ?? false;
		};

		self::assertFalse( ( new \WP_HTTP_Proxy() )->is_enabled(), 'The test site defines no proxy.' );
		self::assertFalse( SiteSendGate::proxy_configured( $read ) );
		self::assertSame( SiteSendGate::PROXY_VARIABLES, $asked, 'Every variable is read when WordPress has no proxy.' );
	}

	public function test_the_integration_site_never_sends(): void {
		SiteOrigin::record_if_absent();

		self::assertSame( 'local', wp_get_environment_type() );
		self::assertSame( 'webhook_craft_not_production', SiteSendGate::from_wordpress()->reason() );
		self::assertFalse( SiteSendGate::from_wordpress()->allows() );
	}

	public function test_an_origin_is_host_port_and_path_without_scheme(): void {
		self::assertSame( 'shop.example.com/store', SiteOrigin::of( 'https://Shop.Example.com/store/' ) );
		self::assertSame( 'shop.example.com', SiteOrigin::of( 'http://shop.example.com' ) );
		self::assertSame( 'shop.example.com:8443/a', SiteOrigin::of( 'https://shop.example.com:8443/a/' ) );
		self::assertSame( '', SiteOrigin::of( 'not a url' ) );
	}

	public function test_the_origin_is_recorded_once_and_a_move_no_longer_matches(): void {
		SiteOrigin::record_if_absent();
		$recorded = SiteOrigin::recorded();
		self::assertSame( SiteOrigin::current(), $recorded );

		$moved = static fn (): string => 'https://clone.example.com/';
		add_filter( 'home_url', $moved );
		try {
			SiteOrigin::record_if_absent();
			self::assertSame( $recorded, SiteOrigin::recorded(), 'An existing origin is never replaced.' );
			self::assertSame( 'clone.example.com', SiteOrigin::current() );

			$gate = new SiteSendGate( 'production', true, SiteOrigin::recorded(), SiteOrigin::current(), false, true, false );
			self::assertSame( 'webhook_craft_origin_mismatch', $gate->reason() );

			// The documented manual step after a deliberate move (D27).
			delete_option( SiteOrigin::OPTION );
			SiteOrigin::record_if_absent();
			self::assertSame( 'clone.example.com', SiteOrigin::recorded() );
		} finally {
			remove_filter( 'home_url', $moved );
		}
	}
}
