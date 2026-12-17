<?php
/**
 * Path and validation result tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Validation;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\Path;
use WPVibes\WebhookCraft\Domain\Validation\ValidationError;
use WPVibes\WebhookCraft\Domain\Validation\ValidationResult;

/**
 * Covers RFC 6901 pointers and the safe result projection.
 */
final class PathAndResultTest extends TestCase {

	public function test_pointer_escapes_tilde_and_slash(): void {
		self::assertSame( '', Path::root()->to_pointer() );
		self::assertSame( '/payload/entries/0/value', Path::root()->with( 'payload' )->with( 'entries' )->with( 0 )->with( 'value' )->to_pointer() );
		self::assertSame( '/a~1b/c~0d/1042', Path::root()->with( 'a/b' )->with( 'c~d' )->with( '1042' )->to_pointer() );
		self::assertSame( '/', Path::root()->with( '' )->to_pointer() );
	}

	public function test_paths_are_immutable(): void {
		$parent = Path::root()->with( 'a' );
		$parent->with( 'b' );

		self::assertSame( array( 'a' ), $parent->segments() );
	}

	public function test_result_projection_has_codes_pointers_and_offsets_only(): void {
		$result = new ValidationResult(
			array(
				new ValidationError( 'webhook_craft_unknown_field', '/payload/ref' ),
				new ValidationError( 'webhook_craft_json_duplicate_key', '', 7 ),
			)
		);

		self::assertFalse( $result->is_valid() );
		self::assertTrue( $result->has( 'webhook_craft_unknown_field', '/payload/ref' ) );
		self::assertFalse( $result->has( 'webhook_craft_unknown_field', '/other' ) );
		self::assertSame( array( 'webhook_craft_unknown_field', 'webhook_craft_json_duplicate_key' ), $result->codes() );
		self::assertSame(
			array(
				array(
					'code'    => 'webhook_craft_unknown_field',
					'pointer' => '/payload/ref',
				),
				array(
					'code'    => 'webhook_craft_json_duplicate_key',
					'pointer' => '',
					'offset'  => 7,
				),
			),
			$result->to_array()
		);
		self::assertTrue( ( new ValidationResult( array() ) )->is_valid() );
	}
}
