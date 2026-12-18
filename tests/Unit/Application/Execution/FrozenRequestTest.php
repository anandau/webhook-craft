<?php
/**
 * Tests for reading frozen requests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Application\Execution;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Application\Execution\FrozenRequest;

/**
 * A stored request is read back exactly, and anything malformed is refused rather than
 * guessed at (ADR-0016, ADR-0017). Synthetic values.
 *
 * @covers \WPVibes\WebhookCraft\Application\Execution\FrozenRequest
 * @covers \WPVibes\WebhookCraft\Application\Execution\StoredRequest
 */
final class FrozenRequestTest extends TestCase {

	/**
	 * A stored request with overrides.
	 *
	 * @param array<string, mixed> $overrides Members to replace.
	 * @param array                $remove    Members to remove.
	 * @phpstan-param list<string> $remove
	 */
	private static function stored( array $overrides = array(), array $remove = array() ): string {
		$data = array_merge(
			array(
				'v'                  => 1,
				'method'             => 'POST',
				'url'                => 'https://example.com/hook',
				'headers'            => array( array( 'X-Source', 'shop' ) ),
				'content_type'       => 'application/json',
				'body_base64'        => sodium_bin2base64( "{\"total\":\"10.50\"}\0", SODIUM_BASE64_VARIANT_ORIGINAL ),
				'timeout_seconds'    => 15,
				'authentication'     => 'bearer',
				'credential_id'      => 7,
				'idempotency_header' => 'Idempotency-Key',
			),
			$overrides
		);
		foreach ( $remove as $key ) {
			unset( $data[ $key ] );
		}

		return (string) json_encode( $data );
	}

	public function test_a_stored_request_reads_back_exactly(): void {
		$request = FrozenRequest::decode( self::stored() );

		self::assertSame( array( 'POST', 'https://example.com/hook', array( array( 'X-Source', 'shop' ) ), 'application/json' ), array( $request->method, $request->url, $request->headers, $request->content_type ) );
		self::assertSame( "{\"total\":\"10.50\"}\0", $request->body, 'Body bytes are exact.' );
		self::assertSame( array( 15, 'bearer', 7, 'Idempotency-Key' ), array( $request->timeout_seconds, $request->authentication, $request->credential_id, $request->idempotency_header ) );
	}

	public function test_a_request_frozen_before_2c_has_no_idempotency_header(): void {
		$absent  = array(
			'body_base64'    => null,
			'content_type'   => null,
			'authentication' => 'none',
			'credential_id'  => null,
		);
		$request = FrozenRequest::decode( self::stored( $absent, array( 'idempotency_header' ) ) );

		self::assertSame( array( null, null, null, null ), array( $request->body, $request->content_type, $request->credential_id, $request->idempotency_header ) );
	}

	public function test_every_request_a_flow_can_plan_is_accepted(): void {
		$accepted = array(
			'GET without a body' => array(
				'method'       => 'GET',
				'body_base64'  => null,
				'content_type' => null,
			),
			'text media type'    => array( 'content_type' => 'text/plain; charset=utf-8' ),
			'form body'          => array( 'content_type' => 'application/x-www-form-urlencoded' ),
			'no headers'         => array( 'headers' => array() ),
			'shortest timeout'   => array( 'timeout_seconds' => 1 ),
			'longest timeout'    => array( 'timeout_seconds' => 30 ),
			'API key'            => array( 'authentication' => 'api_key_header' ),
			'no idempotency'     => array( 'idempotency_header' => null ),
			'empty body'         => array( 'body_base64' => '' ),
			'tab in a value'     => array( 'headers' => array( array( 'X-Source', "a\tb" ) ) ),
		);

		foreach ( $accepted as $label => $overrides ) {
			$request = FrozenRequest::decode( self::stored( $overrides ) );
			self::assertSame( array( $overrides['method'] ?? 'POST', $overrides['timeout_seconds'] ?? 15, $overrides['authentication'] ?? 'bearer' ), array( $request->method, $request->timeout_seconds, $request->authentication ), $label );
		}
	}

	public function test_anything_malformed_is_refused(): void {
		$cases = array(
			'not JSON'          => '{',
			'other version'     => self::stored( array( 'v' => 2 ) ),
			'no headers'        => self::stored( array(), array( 'headers' ) ),
			'header not a pair' => self::stored( array( 'headers' => array( array( 'X-Source' ) ) ) ),
			'header not text'   => self::stored( array( 'headers' => array( array( 'X-Count', 3 ) ) ) ),
			'bad base64'        => self::stored( array( 'body_base64' => '%%%' ) ),
			'body not text'     => self::stored( array( 'body_base64' => 5 ) ),
			'timeout as text'   => self::stored( array( 'timeout_seconds' => '15' ) ),
			'credential text'   => self::stored( array( 'credential_id' => '7' ) ),
			'no method'         => self::stored( array(), array( 'method' ) ),
			'no url'            => self::stored( array(), array( 'url' ) ),
			'header name list'  => self::stored( array( 'idempotency_header' => array( 'A' ) ) ),
			'a JSON list'       => '[]',
			'unknown member'    => self::stored( array( 'extra' => 1 ) ),
			'no body member'    => self::stored( array(), array( 'body_base64' ) ),
			'no content type'   => self::stored( array(), array( 'content_type' ) ),
			'no credential'     => self::stored( array(), array( 'credential_id' ) ),
			'no authentication' => self::stored( array(), array( 'authentication' ) ),
			'no timeout'        => self::stored( array(), array( 'timeout_seconds' ) ),
			'no version'        => self::stored( array(), array( 'v' ) ),
			'method TRACE'      => self::stored( array( 'method' => 'TRACE' ) ),
			'method lowercase'  => self::stored( array( 'method' => 'post' ) ),
			'timeout zero'      => self::stored( array( 'timeout_seconds' => 0 ) ),
			'timeout too long'  => self::stored( array( 'timeout_seconds' => 999 ) ),
			'empty url'         => self::stored( array( 'url' => '' ) ),
			'url too long'      => self::stored( array( 'url' => 'https://example.com/' . str_repeat( 'a', 8192 ) ) ),
			'headers an object' => self::stored( array( 'headers' => array( 'X-Source' => 'shop' ) ) ),
			'header of three'   => self::stored( array( 'headers' => array( array( 'X-Source', 'shop', 'more' ) ) ) ),
			'header keyed'      => self::stored(
				array(
					'headers' => array(
						array(
							'name'  => 'X-Source',
							'value' => 'shop',
						),
					),
				)
			),
			'header CR LF'      => self::stored( array( 'headers' => array( array( 'X-Source', "shop\r\nX-Other: 1" ) ) ) ),
			'header name space' => self::stored( array( 'headers' => array( array( 'X Source', 'shop' ) ) ) ),
			'authorization'     => self::stored( array( 'headers' => array( array( 'Authorization', 'Bearer x' ) ) ) ),
			'host'              => self::stored( array( 'headers' => array( array( 'Host', 'example.org' ) ) ) ),
			'delivery id'       => self::stored( array( 'headers' => array( array( 'X-Webhook-Craft-Delivery-Id', 'x' ) ) ) ),
			'idempotency twice' => self::stored( array( 'headers' => array( array( 'idempotency-key', 'x' ) ) ) ),
			'duplicate header'  => self::stored( array( 'headers' => array( array( 'X-Source', 'a' ), array( 'x-source', 'b' ) ) ) ),
			'content type hdr'  => self::stored( array( 'headers' => array( array( 'Content-Type', 'text/plain' ) ) ) ),
			'too many headers'  => self::stored( array( 'headers' => array_map( static fn ( int $i ): array => array( 'X-H' . $i, 'v' ), range( 1, 65 ) ) ) ),
			'empty idempotency' => self::stored( array( 'idempotency_header' => '' ) ),
			'idempotency space' => self::stored( array( 'idempotency_header' => 'Idempotency Key' ) ),
			'idempotency auth'  => self::stored( array( 'idempotency_header' => 'Authorization' ) ),
			'body, no type'     => self::stored( array( 'content_type' => null ) ),
			'type, no body'     => self::stored( array( 'body_base64' => null ) ),
			'type with CR LF'   => self::stored( array( 'content_type' => "application/json\r\nX-A: 1" ) ),
			'GET with a body'   => self::stored( array( 'method' => 'GET' ) ),
			'none with id'      => self::stored( array( 'authentication' => 'none' ) ),
			'bearer without id' => self::stored( array( 'credential_id' => null ) ),
			'credential zero'   => self::stored( array( 'credential_id' => 0 ) ),
			'unknown auth'      => self::stored( array( 'authentication' => 'digest' ) ),
			'body too large'    => self::stored( array( 'body_base64' => sodium_bin2base64( str_repeat( 'a', 524289 ), SODIUM_BASE64_VARIANT_ORIGINAL ) ) ),
		);

		// JSON objects must not pass for lists, even with numeric keys.
		$valid = self::stored();
		$pair  = '[["X-Source","shop"]]';
		self::assertStringContainsString( '"headers":' . $pair, $valid );
		$cases['headers empty object']   = str_replace( '"headers":' . $pair, '"headers":{}', $valid );
		$cases['headers numeric object'] = str_replace( '"headers":' . $pair, '"headers":{"0":["X-Source","shop"]}', $valid );
		$cases['pair numeric object']    = str_replace( '"headers":' . $pair, '"headers":[{"0":"X-Source","1":"shop"}]', $valid );
		$cases['root numeric object']    = '{"0":1}';
		$cases['root a list of pairs']   = '[["v",1]]';

		foreach ( $cases as $label => $json ) {
			try {
				FrozenRequest::decode( $json );
				self::fail( 'Read: ' . $label );
			} catch ( \RuntimeException $e ) {
				self::assertSame( 'webhook_craft_request_unreadable', $e->getMessage(), $label );
			}
		}
	}
}
