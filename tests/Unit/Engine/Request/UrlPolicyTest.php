<?php
/**
 * Tests for the destination URL policy.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Request;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Engine\Request\UrlPolicy;

/**
 * Destination URL rules and query appending.
 *
 * @covers \WPVibes\WebhookCraft\Engine\Request\UrlPolicy
 */
final class UrlPolicyTest extends TestCase {

	public function test_public_https_urls_are_accepted(): void {
		foreach (
			array(
				'https://example.com',
				'https://example.com/',
				'https://hooks.example.com/catch/123/abc?source=wp&mode=live',
				'https://EXAMPLE.com:8080/path',
				'https://example.com:443/path',
				'https://93.184.216.34/hook',
				'https://[2606:2800:220:1:248:1893:25c8:1946]/hook',
				'https://example.com/path?flag',
				'https://xn--bcher-kva.example/p%C3%A4th',
			) as $url
		) {
			self::assertNull( UrlPolicy::violation( $url ), $url );
		}
	}

	public function test_unsafe_urls_are_rejected_with_a_code(): void {
		$cases = array(
			'http://example.com/hook'            => 'webhook_craft_url_not_https',
			'ftp://example.com/hook'             => 'webhook_craft_url_not_https',
			'https://example.com/hook#part'      => 'webhook_craft_url_fragment',
			'https://user:pass@example.com/hook' => 'webhook_craft_url_userinfo',
			'https://token@example.com/hook'     => 'webhook_craft_url_userinfo',
			'https:///hook'                      => 'webhook_craft_invalid_url',
			'https://exa mple.com/'              => 'webhook_craft_invalid_url',
			'https://bücher.example/'            => 'webhook_craft_invalid_url',
			'https://example.com:0/'             => 'webhook_craft_invalid_url',
			'https://example.com:70000/'         => 'webhook_craft_invalid_url',
			'https://example.com:8443/'          => 'webhook_craft_url_port_not_allowed',
			'https://example.com:80/'            => 'webhook_craft_url_port_not_allowed',
			'https://example.com:22/'            => 'webhook_craft_url_port_not_allowed',
			'https://-bad-.example/'             => 'webhook_craft_invalid_url',
			'https://example.com./'              => 'webhook_craft_invalid_url',
			'https://0x7f.1/'                    => 'webhook_craft_invalid_url',
			'https://2130706433/'                => 'webhook_craft_invalid_url',
			'https://localhost/hook'             => 'webhook_craft_url_host_not_public',
			'https://api.localhost/hook'         => 'webhook_craft_url_host_not_public',
			'https://printer.local/'             => 'webhook_craft_url_host_not_public',
			'https://metadata.google.internal/'  => 'webhook_craft_url_host_not_public',
			'https://router.home.arpa/'          => 'webhook_craft_url_host_not_public',
			'https://127.0.0.1/'                 => 'webhook_craft_url_host_not_public',
			'https://10.1.2.3/'                  => 'webhook_craft_url_host_not_public',
			'https://172.16.0.1/'                => 'webhook_craft_url_host_not_public',
			'https://192.168.1.1/'               => 'webhook_craft_url_host_not_public',
			'https://169.254.169.254/latest'     => 'webhook_craft_url_host_not_public',
			'https://100.64.0.1/'                => 'webhook_craft_url_host_not_public',
			'https://0.0.0.0/'                   => 'webhook_craft_url_host_not_public',
			'https://224.0.0.1/'                 => 'webhook_craft_url_host_not_public',
			'https://[::1]/'                     => 'webhook_craft_url_host_not_public',
			'https://[fe80::1]/'                 => 'webhook_craft_url_host_not_public',
			'https://[fc00::1]/'                 => 'webhook_craft_url_host_not_public',
			'https://[ff02::1]/'                 => 'webhook_craft_url_host_not_public',
			'https://[::ffff:127.0.0.1]/'        => 'webhook_craft_url_host_not_public',
			'https://[::ffff:8.8.8.8]/'          => 'webhook_craft_url_host_not_public',
			'https://[not-an-ip]/'               => 'webhook_craft_invalid_url',
			'https://example.com/hook?a=1&a=2'   => 'webhook_craft_query_key_ambiguous',
			'https://example.com/hook?a=1&%61=2' => 'webhook_craft_query_key_ambiguous',
			'https://example.com/' . str_repeat( 'a', 2040 ) => 'webhook_craft_invalid_url',
		);

		foreach ( $cases as $url => $code ) {
			self::assertSame( $code, UrlPolicy::violation( (string) $url ), (string) $url );
		}
	}

	public function test_query_parameters_are_appended_once_with_rfc3986_encoding(): void {
		self::assertSame( 'https://example.com/hook', UrlPolicy::with_query( 'https://example.com/hook', array() ) );
		self::assertSame(
			'https://example.com/hook?name=Ram%20Sh%C4%81rma&tag=a%2Bb%26c~',
			UrlPolicy::with_query( 'https://example.com/hook', array( array( 'name', 'Ram Shārma' ), array( 'tag', 'a+b&c~' ) ) )
		);
		self::assertSame( 'https://example.com/hook?x=1&y=2', UrlPolicy::with_query( 'https://example.com/hook?x=1', array( array( 'y', '2' ) ) ) );
		self::assertSame( 'https://example.com/hook?y=2', UrlPolicy::with_query( 'https://example.com/hook?', array( array( 'y', '2' ) ) ) );
		self::assertSame( 'https://example.com/?a%20b=', UrlPolicy::with_query( 'https://example.com/', array( array( 'a b', '' ) ) ) );
	}

	public function test_appended_keys_may_not_repeat_or_collide(): void {
		foreach (
			array(
				array( 'https://example.com/hook?x=1', array( array( 'x', '2' ) ), '/destination/query/0/key' ),
				array( 'https://example.com/hook', array( array( 'y', '1' ), array( 'y', '2' ) ), '/destination/query/1/key' ),
			) as $case
		) {
			try {
				UrlPolicy::with_query( $case[0], $case[1] );
				self::fail( 'The key was accepted.' );
			} catch ( RequestPlanException $e ) {
				self::assertSame( 'webhook_craft_query_key_ambiguous', $e->getMessage() );
				self::assertSame( $case[2], $e->pointer );
			}
		}
	}

	public function test_structured_keys_are_checked_against_the_url_decoded(): void {
		self::assertNull( UrlPolicy::colliding_key( 'https://example.com/hook?v=1', array( 'a', 'b' ) ) );
		self::assertNull( UrlPolicy::colliding_key( 'https://example.com/hook', array() ) );
		self::assertSame( 0, UrlPolicy::colliding_key( 'https://example.com/hook?v=1', array( 'v' ) ) );
		self::assertSame( 1, UrlPolicy::colliding_key( 'https://example.com/hook?so%75rce=x', array( 'a', 'source' ) ) );
		self::assertSame( 0, UrlPolicy::colliding_key( 'https://example.com/hook?a%20b', array( 'a b' ) ) );
		self::assertSame( 2, UrlPolicy::colliding_key( 'https://example.com/hook', array( 'a', 'b', 'a' ) ) );
	}
}
