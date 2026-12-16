<?php
/**
 * Architecture boundary and fixture contract tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;

/**
 * Guards the pure-core boundary (ARCHITECTURE.md §3.1, §5) and keeps PHP limits, the shared
 * JSON Schema and synthetic fixtures consistent.
 */
final class CoreBoundaryTest extends TestCase {

	private const ROOT = __DIR__ . '/../../..';

	/**
	 * Tokens that must never appear in domain code.
	 */
	private const FORBIDDEN = array(
		'WP_Post',
		'WC_Order',
		'WP_Error',
		'wpdb',
		'add_action',
		'add_filter',
		'do_action',
		'apply_filters',
		'get_option',
		'wp_remote_',
		'wp_safe_remote_',
		'curl_',
		'file_get_contents',
		'WooCommerce',
		'wc_get_',
		'eval(',
	);

	public function test_domain_has_no_platform_dependencies(): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::ROOT . '/src/Domain' ) );
		$count = 0;

		foreach ( $files as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}

			++$count;
			$code = $this->code_without_comments( $file->getPathname() );
			foreach ( self::FORBIDDEN as $token ) {
				self::assertStringNotContainsString( $token, $code, $file->getFilename() . ' references ' . $token );
			}
		}

		self::assertGreaterThan( 10, $count );
	}

	public function test_schema_version_and_limits_match_flow_schema(): void {
		$schema = $this->json( FlowSchema::SCHEMA_FILE );
		$defs   = $schema['$defs'];

		self::assertSame( FlowSchema::CURRENT_VERSION, $schema['properties']['schema_version']['const'] );
		self::assertSame( FlowSchema::MAX_TRANSFORMS_PER_NODE, $defs['nodeCommon']['properties']['transforms']['maxItems'] );
		self::assertSame( FlowSchema::MAX_CONDITION_RULES, $defs['conditionGroup']['properties']['children']['maxItems'] );
		self::assertSame( FlowSchema::MAX_HEADERS, $defs['destination']['properties']['headers']['maxItems'] );
		self::assertSame( FlowSchema::MAX_QUERY_PARAMETERS, $defs['destination']['properties']['query']['maxItems'] );
		self::assertSame( FlowSchema::MAX_URL_BYTES, $defs['destination']['properties']['url']['maxLength'] );
		self::assertSame( FlowSchema::MAX_HEADER_BYTES, $defs['destination']['properties']['headers']['items']['properties']['value']['maxLength'] );
		self::assertSame( FlowSchema::MAX_ATTEMPTS, $defs['delivery']['properties']['max_attempts']['maximum'] );
		self::assertSame( FlowSchema::MIN_ATTEMPTS, $defs['delivery']['properties']['max_attempts']['minimum'] );
		self::assertSame( FlowSchema::MAX_TIMEOUT_SECONDS, $defs['destination']['properties']['timeout_seconds']['maximum'] );
		self::assertSame( FlowSchema::RESERVED_KEYS, $defs['objectKey']['not']['enum'] );
	}

	public function test_fixtures_preserve_object_versus_list_and_exact_types(): void {
		$flow     = $this->decode_objects( 'tests/Fixtures/flows/order-pilot.v1.json' );
		$expected = $this->decode_objects( 'tests/Fixtures/expected/order-pilot.payload.json' );
		$sample   = $this->decode_objects( 'tests/Fixtures/samples/order-1042.synthetic.json' );

		self::assertSame( FlowSchema::CURRENT_VERSION, $flow->schema_version );
		self::assertInstanceOf( \stdClass::class, $flow->trigger->options, 'Empty options stay an object.' );
		self::assertSame( array(), $flow->destination->headers, 'Empty headers stay a list.' );

		self::assertSame( '849.00', $expected->total );
		self::assertSame( '1042', $expected->order_number );
		self::assertIsList( $expected->items );
		self::assertSame( 2, $expected->items[0]->qty );

		self::assertTrue( $sample->synthetic );
		self::assertNull( $sample->fields->{'order.paid_at'} );
		self::assertFalse( property_exists( $sample->fields, 'order.shipping.phone' ), 'Absent field stays missing, not null.' );
		self::assertSame( 0, $sample->fields->{'order.customer_id'}, 'Guest customer ID is integer zero.' );
	}

	/**
	 * Returns PHP source with comments removed, so documentation may name platforms.
	 *
	 * @param string $path Absolute path.
	 */
	private function code_without_comments( string $path ): string {
		$code = '';
		foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code .= is_array( $token ) ? $token[1] : $token;
		}

		return $code;
	}

	/**
	 * Decodes a repository JSON file as associative arrays.
	 *
	 * @param string $path Relative path.
	 * @return array<string, mixed>
	 */
	private function json( string $path ): array {
		$data = json_decode( (string) file_get_contents( self::ROOT . '/' . $path ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $data );

		return $data;
	}

	/**
	 * Decodes a repository JSON file keeping objects as stdClass.
	 *
	 * @param string $path Relative path.
	 * @return mixed
	 */
	private function decode_objects( string $path ): mixed {
		return json_decode( (string) file_get_contents( self::ROOT . '/' . $path ), false, 512, JSON_THROW_ON_ERROR );
	}
}
