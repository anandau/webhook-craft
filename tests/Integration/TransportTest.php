<?php
/**
 * Integration tests for the WordPress transport.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Execution\OutboundRequest;
use WPVibes\WebhookCraft\Application\Execution\TransportResult;
use WPVibes\WebhookCraft\Infrastructure\Http\WordPressTransport;
use WPVibes\WebhookCraft\Tests\Support\FakeResolver;

/**
 * The transport as WordPress runs it (ARCHITECTURE.md §10, §17.2; ADR-0018; decisions D26,
 * D28), with fake DNS and WordPress's own `pre_http_request` short-circuit as the fake HTTP
 * adapter: nothing is resolved or sent. Documentation addresses and example.com only.
 */
final class TransportTest extends IntegrationTestCase {

	private const URL = 'https://hooks.example.com/catch/1?source=wp';

	/**
	 * Requests WordPress was asked to make: URL and parsed arguments.
	 *
	 * @var list<array{string, array<string, mixed>}>
	 */
	private array $sent = array();

	/**
	 * What the fake HTTP adapter answers.
	 *
	 * @var array<string, mixed>|\WP_Error
	 */
	private array|\WP_Error $answer = array();

	/**
	 * Whether the pinning hook was registered while WordPress handled the request.
	 *
	 * @var bool
	 */
	private bool $pinning = false;

	/**
	 * The pinning hook seen while WordPress handled the request.
	 *
	 * @var callable|null
	 */
	private $pin_hook = null;

	protected function setUp(): void {
		parent::setUp();
		$this->answer = self::response( 202, array() );
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tearDown();
	}

	/**
	 * Records the request and answers it without any network.
	 *
	 * @param mixed  $pre  Earlier answer.
	 * @param array  $args Parsed arguments.
	 * @param string $url  URL.
	 * @phpstan-param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fake_http( $pre, array $args, string $url ): array|\WP_Error {
		$this->sent[]   = array( $url, $args );
		$hooks          = $GLOBALS['wp_filter']['http_api_curl']->callbacks[ PHP_INT_MAX ] ?? array();
		$this->pinning  = array() !== $hooks;
		$this->pin_hook = array() !== $hooks ? reset( $hooks )['function'] : null;

		return $this->answer;
	}

	/**
	 * A response as WordPress returns it.
	 *
	 * @param int|string           $status  Status.
	 * @param array<string, mixed> $headers Headers.
	 * @return array<string, mixed>
	 */
	private static function response( int|string $status, array $headers ): array {
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => 'receiver body, never read',
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A request to a URL.
	 *
	 * @param string      $url  URL.
	 * @param string|null $body Body.
	 */
	private static function request( string $url = self::URL, ?string $body = "{\"a\":1}\0" ): OutboundRequest {
		return new OutboundRequest(
			'POST',
			$url,
			array(
				array( 'X-Source', 'shop' ),
				array( 'Content-Type', 'application/json' ),
				array( 'Authorization', 'Bearer synthetic-token' ),
			),
			$body,
			12
		);
	}

	/**
	 * A transport over a fake resolver.
	 *
	 * @param FakeResolver|null $resolver Resolver; hooks.example.com is public by default.
	 */
	private static function transport( ?FakeResolver $resolver = null ): WordPressTransport {
		return new WordPressTransport( $resolver ?? new FakeResolver( array( 'hooks.example.com' => array( '93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946' ) ) ), 'Webhook-Craft/test' );
	}

	public function test_a_request_is_sent_with_the_safe_options_and_its_exact_bytes(): void {
		$this->answer = self::response( 503, array( 'Retry-After' => '120' ) );

		$result = self::transport()->send( self::request() );

		self::assertSame( array( TransportResult::RESPONSE, 503, '120' ), array( $result->kind, $result->status, $result->retry_after ) );
		self::assertCount( 1, $this->sent );
		list( $url, $args ) = $this->sent[0];
		self::assertSame( self::URL, $url );
		self::assertSame( 'POST', $args['method'] );
		self::assertSame( "{\"a\":1}\0", $args['body'], 'Exact bytes.' );
		self::assertSame(
			array(
				'X-Source'      => 'shop',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer synthetic-token',
			),
			$args['headers']
		);
		self::assertSame( array( 12, 0, true, true, WordPressTransport::RESPONSE_LIMIT_BYTES, 'Webhook-Craft/test' ), array( $args['timeout'], $args['redirection'], $args['sslverify'], $args['reject_unsafe_urls'], $args['limit_response_size'], $args['user-agent'] ) );
		self::assertTrue( $this->pinning, 'The pin is in place while WordPress sends.' );
		self::assertFalse( isset( $GLOBALS['wp_filter']['http_api_curl']->callbacks[ PHP_INT_MAX ] ), 'And removed afterwards.' );
		self::assertFalse( isset( $GLOBALS['wp_filter']['https_ssl_verify']->callbacks[ PHP_INT_MAX ] ) );
		self::assertFalse( isset( $GLOBALS['wp_filter']['http_request_args']->callbacks[ PHP_INT_MAX ] ) );
	}

	public function test_another_plugin_cannot_relax_or_extend_the_request(): void {
		$relax = static function ( array $args ): array {
			$args['redirection']         = 5;
			$args['sslverify']           = false;
			$args['reject_unsafe_urls']  = false;
			$args['limit_response_size'] = null;
			$args['headers']['X-Leak']   = 'injected';

			return $args;
		};
		add_filter( 'http_request_args', $relax, 99 );

		try {
			self::transport()->send( self::request() );
		} finally {
			remove_filter( 'http_request_args', $relax, 99 );
		}

		$args = $this->sent[0][1];
		self::assertSame( array( 0, true, true, WordPressTransport::RESPONSE_LIMIT_BYTES ), array( $args['redirection'], $args['sslverify'], $args['reject_unsafe_urls'], $args['limit_response_size'] ) );
		self::assertArrayNotHasKey( 'X-Leak', $args['headers'] );
	}

	public function test_a_name_with_any_non_public_address_is_blocked_unsent(): void {
		$answers = array(
			'loopback'      => array( '93.184.216.34', '127.0.0.1' ),
			'private'       => array( '10.0.0.5' ),
			'link-local'    => array( '169.254.169.254' ),
			'shared'        => array( '100.64.1.1' ),
			'IPv6 loopback' => array( '::1' ),
			'IPv6 local'    => array( '2606:2800:220:1::1', 'fd00::1' ),
			'IPv4-mapped'   => array( '::ffff:10.0.0.1' ),
			'unspecified'   => array( '0.0.0.0' ),
		);

		foreach ( $answers as $label => $addresses ) {
			$result = self::transport( new FakeResolver( array( 'hooks.example.com' => $addresses ) ) )->send( self::request() );

			self::assertSame( array( TransportResult::BLOCKED, 'webhook_craft_destination_not_public' ), array( $result->kind, $result->error_code ), $label );
		}

		self::assertSame( array(), $this->sent, 'Nothing reached WordPress HTTP.' );
	}

	public function test_a_name_that_does_not_resolve_is_proven_not_sent(): void {
		$resolver = new FakeResolver( array( 'hooks.example.com' => null ) );

		$result = self::transport( $resolver )->send( self::request() );

		self::assertSame( array( TransportResult::NOT_SENT, 'webhook_craft_dns_failed' ), array( $result->kind, $result->error_code ) );
		self::assertSame( array( 'hooks.example.com' ), $resolver->asked );
		self::assertSame( array(), $this->sent );
	}

	public function test_an_ip_literal_is_checked_without_resolution(): void {
		$resolver = new FakeResolver();

		$result = self::transport( $resolver )->send( self::request( 'https://93.184.216.34/hook' ) );

		self::assertSame( TransportResult::RESPONSE, $result->kind );
		self::assertSame( array(), $resolver->asked );
		self::assertFalse( $this->pinning, 'An address needs no pin.' );
	}

	public function test_the_endpoint_policy_is_applied_again_before_sending(): void {
		$cases = array(
			'https://hooks.example.com:8443/x' => 'webhook_craft_url_port_not_allowed',
			'http://hooks.example.com/x'       => 'webhook_craft_url_not_https',
			'https://10.0.0.1/x'               => 'webhook_craft_url_host_not_public',
			'https://user@hooks.example.com/x' => 'webhook_craft_url_userinfo',
		);

		foreach ( $cases as $url => $code ) {
			$result = self::transport()->send( self::request( $url ) );

			self::assertSame( array( TransportResult::BLOCKED, $code ), array( $result->kind, $result->error_code ), $code );
		}

		self::assertSame( array(), $this->sent );
	}

	public function test_failures_are_not_sent_only_when_cURL_proves_it(): void {
		$cases = array(
			array( 'cURL error 6: Could not resolve host', TransportResult::NOT_SENT, 'webhook_craft_dns_failed' ),
			array( 'cURL error 7: Failed to connect', TransportResult::NOT_SENT, 'webhook_craft_connect_failed' ),
			array( 'cURL error 35: SSL connect error', TransportResult::NOT_SENT, 'webhook_craft_tls_failed' ),
			array( 'cURL error 60: SSL certificate problem', TransportResult::NOT_SENT, 'webhook_craft_tls_failed' ),
			array( 'cURL error 28: Operation timed out after 12001 ms', TransportResult::UNKNOWN, 'webhook_craft_timeout' ),
			array( 'cURL error 52: Empty reply from server', TransportResult::UNKNOWN, 'webhook_craft_transport_error' ),
			array( 'cURL error 56: Recv failure: Connection reset by peer', TransportResult::UNKNOWN, 'webhook_craft_transport_error' ),
			array( 'A valid URL was not provided.', TransportResult::UNKNOWN, 'webhook_craft_transport_error' ),
		);

		foreach ( $cases as list( $message, $kind, $code ) ) {
			$this->answer = new \WP_Error( 'http_request_failed', $message );

			$result = self::transport()->send( self::request() );

			self::assertSame( array( $kind, $code ), array( $result->kind, $result->error_code ), $message );
		}
	}

	public function test_a_malformed_response_is_unknown_and_its_body_is_never_kept(): void {
		$this->answer = self::response( '', array() );
		$result       = self::transport()->send( self::request() );
		self::assertSame( array( TransportResult::UNKNOWN, 'webhook_craft_response_malformed' ), array( $result->kind, $result->error_code ) );

		$this->answer = self::response( 200, array() );
		$result       = self::transport()->send( self::request() );
		self::assertSame( array( TransportResult::RESPONSE, 200, null ), array( $result->kind, $result->status, $result->retry_after ) );
		self::assertStringNotContainsString( 'receiver body', (string) wp_json_encode( $result ) );
	}

	public function test_a_pin_cURL_refuses_abandons_the_request_unsent(): void {
		// WordPress fires http_api_curl just before cURL sends; a refused pin surfaces as this
		// error, which nothing but the pinning hook produces.
		$this->answer = new \WP_Error( 'http_request_failed', WordPressTransport::PIN_FAILED );

		$result = self::transport()->send( self::request() );

		self::assertSame( array( TransportResult::NOT_SENT, WordPressTransport::PIN_FAILED ), array( $result->kind, $result->error_code ) );
	}

	public function test_the_pinning_hook_aborts_unless_cURL_takes_the_pin(): void {
		self::transport()->send( self::request() );

		$hook = $this->pin_hook;
		if ( ! is_callable( $hook ) ) {
			self::fail( 'The pinning hook was not registered during the request.' );
		}

		$hook( 'not a cURL handle', array(), 'https://other.example.com/' );

		$this->expectException( \WpOrg\Requests\Exception::class );
		$this->expectExceptionMessage( WordPressTransport::PIN_FAILED );
		$hook( 'not a cURL handle', array(), self::URL );
	}

	public function test_a_request_without_a_body_sends_none(): void {
		self::transport()->send( self::request( self::URL, null ) );

		self::assertNull( $this->sent[0][1]['body'] );
	}
}
