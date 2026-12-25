<?php
/**
 * JSON Pointer tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Integrations\Ai;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Ai\DefinitionDiff;
use WPVibes\WebhookCraft\Integrations\Ai\JsonPointer;

/**
 * RFC 6901 pointers, and the diff that reports them (ADR-0032 §4).
 */
final class JsonPointerTest extends TestCase {

	public function test_segments_unescape_and_round_trip(): void {
		self::assertSame( array(), JsonPointer::segments( '' ) );
		self::assertSame( array( 'a/b', 'c~d', '0' ), JsonPointer::segments( '/a~1b/c~0d/0' ) );
		self::assertSame( '/a~1b/c~0d/0', JsonPointer::of( array( 'a/b', 'c~d', '0' ) ) );
		self::assertNull( JsonPointer::segments( 'payload' ) );
		self::assertNull( JsonPointer::segments( '/a~2' ) );
	}

	public function test_get_reads_members_and_elements(): void {
		$value = self::json( '{"a":[{"b":1},{"b":2}],"01":true}' );

		self::assertSame( '2', self::text( JsonPointer::get( $value, array( 'a', '1', 'b' ) ) ) );
		self::assertSame( 'true', self::text( JsonPointer::get( $value, array( '01' ) ) ) );
		self::assertNull( JsonPointer::get( $value, array( 'a', '01' ) ), 'A list index has no leading zero.' );
		self::assertNull( JsonPointer::get( $value, array( 'a', '2' ) ) );
		self::assertNull( JsonPointer::get( $value, array( 'a', '-' ) ) );
	}

	public function test_set_replaces_or_adds_a_last_member(): void {
		$value = self::json( '{"a":[{"b":1}],"z":0}' );

		self::assertSame( '{"a":[{"b":1,"c":[]}],"z":0}', self::text( JsonPointer::set( $value, array( 'a', '0', 'c' ), DataValue::list_of( array() ) ) ) );
		self::assertSame( '{"a":[{"b":"x"}],"z":0}', self::text( JsonPointer::set( $value, array( 'a', '0', 'b' ), DataValue::string( 'x' ) ) ) );
		self::assertNull( JsonPointer::set( $value, array( 'a', '1', 'b' ), DataValue::null() ) );
		self::assertNull( JsonPointer::set( $value, array( 'q', 'r' ), DataValue::null() ) );
	}

	public function test_the_diff_lists_changes_by_pointer(): void {
		$diff = DefinitionDiff::between(
			self::json( '{"a":1,"b":{"c":"x","d":[1,2]},"gone":null,"t":"1"}' ),
			self::json( '{"a":1,"b":{"c":"y","d":[1]},"new":{},"t":1}' )
		);

		self::assertFalse( $diff['truncated'] );
		self::assertSame(
			array(
				array(
					'op'      => 'change',
					'pointer' => '/b/c',
				),
				array(
					'op'      => 'remove',
					'pointer' => '/b/d/1',
				),
				array(
					'op'      => 'remove',
					'pointer' => '/gone',
				),
				array(
					'op'      => 'change',
					'pointer' => '/t',
				),
				array(
					'op'      => 'add',
					'pointer' => '/new',
				),
			),
			$diff['operations']
		);
	}

	public function test_the_diff_stops_at_its_limit(): void {
		$after = self::json( '[' . implode( ',', range( 1, DefinitionDiff::MAX + 5 ) ) . ']' );
		$diff  = DefinitionDiff::between( self::json( '[]' ), $after );

		self::assertTrue( $diff['truncated'] );
		self::assertCount( DefinitionDiff::MAX, $diff['operations'] );
	}

	/**
	 * Decodes JSON.
	 *
	 * @param string $json JSON.
	 */
	private static function json( string $json ): DataValue {
		return StrictJsonDecoder::for_configuration()->decode( $json );
	}

	/**
	 * Serializes a value.
	 *
	 * @param DataValue|null $value Value.
	 */
	private static function text( ?DataValue $value ): string {
		self::assertNotNull( $value );

		return JsonSerializer::for_configuration()->serialize( $value );
	}
}
