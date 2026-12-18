<?php
/**
 * Tests for address pinning entries.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\Http\WordPressTransport;

/**
 * The `CURLOPT_RESOLVE` entry names the host, port and one checked address, IPv4 first and
 * IPv6 in brackets (decision D26; ADR-0018). Documentation addresses only.
 *
 * @covers \WPVibes\WebhookCraft\Infrastructure\Http\WordPressTransport::pin
 */
final class WordPressTransportPinTest extends TestCase {

	public function test_a_pin_prefers_ipv4_and_brackets_ipv6(): void {
		self::assertSame( 'hooks.example.com:443:203.0.113.10', WordPressTransport::pin( 'hooks.example.com', 443, array( '2001:db8::10', '203.0.113.10' ) ) );
		self::assertSame( 'hooks.example.com:8080:[2001:db8::10]', WordPressTransport::pin( 'hooks.example.com', 8080, array( '2001:db8::10' ) ) );
	}
}
