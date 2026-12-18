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
