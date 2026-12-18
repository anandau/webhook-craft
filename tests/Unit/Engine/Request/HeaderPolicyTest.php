<?php
/**
 * Tests for the static header policy.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Request;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Engine\Request\HeaderPolicy;

/**
 * Static header rules.
 *
 * @covers \WPVibes\WebhookCraft\Engine\Request\HeaderPolicy
 */
final class HeaderPolicyTest extends TestCase {

	public function test_ordinary_headers_are_accepted(): void {
		self::assertNull( HeaderPolicy::violation( array(), 'json' ) );
		self::assertNull( HeaderPolicy::violation( array( array( 'X-Source', 'wordpress' ), array( 'Accept', "application/json\t" ) ), 'json' ) );
		self::assertNull( HeaderPolicy::violation( array( array( 'Content-Type', 'text/csv; charset=utf-8' ) ), 'text' ) );
	}

	public function test_violations_name_the_header_and_member(): void {
		$cases = array(
			array( array( array( 'Bad Name', 'x' ) ), 'json', array(), array( 'webhook_craft_invalid_header_name', 0, 'name' ) ),
			array( array( array( 'X-A', 'x' ), array( 'Host', 'example.com' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 1, 'name' ) ),
			array( array( array( 'content-length', '1' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'Transfer-Encoding', 'chunked' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'AUTHORIZATION', 'Bearer x' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'Cookie', 'a=b' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'X-Webhook-Craft-Delivery-Id', 'x' ) ), 'json', array(), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'X-Api-Key', 'x' ) ), 'json', array( 'x-api-key' ), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'Idempotency-Key', 'x' ) ), 'json', array( 'Idempotency-Key' ), array( 'webhook_craft_header_reserved', 0, 'name' ) ),
			array( array( array( 'X-A', '1' ), array( 'x-a', '2' ) ), 'json', array(), array( 'webhook_craft_header_duplicate', 1, 'name' ) ),
			array( array( array( 'X-A', "a\r\nX-B: b" ) ), 'json', array(), array( 'webhook_craft_invalid_header_value', 0, 'value' ) ),
			array( array( array( 'X-A', "a\0" ) ), 'json', array(), array( 'webhook_craft_invalid_header_value', 0, 'value' ) ),
			array( array( array( 'X-A', str_repeat( 'a', 2049 ) ) ), 'json', array(), array( 'webhook_craft_invalid_header_value', 0, 'value' ) ),
			array( array( array( 'Content-Type', 'text/plain' ) ), 'json', array(), array( 'webhook_craft_content_type_not_allowed', 0, 'value' ) ),
			array( array( array( 'Content-Type', 'text/plain; charset=latin1' ) ), 'text', array(), array( 'webhook_craft_content_type_not_allowed', 0, 'value' ) ),
		);

		foreach ( $cases as $index => $case ) {
			self::assertSame( $case[3], HeaderPolicy::violation( $case[0], $case[1], $case[2] ), (string) $index );
		}
	}
}
