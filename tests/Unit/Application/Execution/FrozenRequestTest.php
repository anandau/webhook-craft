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
			'body_base64'   => null,
			'content_type'  => null,
			'credential_id' => null,
		);
		$request = FrozenRequest::decode( self::stored( $absent, array( 'idempotency_header' ) ) );

		self::assertSame( array( null, null, null, null ), array( $request->body, $request->content_type, $request->credential_id, $request->idempotency_header ) );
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
		);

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
