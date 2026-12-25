<?php
/**
 * Tests for record names.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RecordName;

/**
 * A shortened name never ends inside a character, so a copy's name is still valid UTF-8.
 *
 * @covers \WPVibes\WebhookCraft\Infrastructure\Persistence\RecordName
 */
final class RecordNameTest extends TestCase {

	public function test_a_name_that_fits_is_kept(): void {
		self::assertSame( 'Orders to CRM', RecordName::fit( 'Orders to CRM', 191 ) );
	}

	public function test_a_cut_inside_a_character_drops_the_whole_character(): void {
		// "é" is two bytes and "€" three: a cut after their first byte keeps neither.
		self::assertSame( 'ab', RecordName::fit( 'abé', 3 ) );
		self::assertSame( 'ab', RecordName::fit( 'ab€', 3 ) );
		self::assertSame( 'ab', RecordName::fit( 'ab€', 4 ) );
		self::assertSame( 'ab€', RecordName::fit( 'ab€x', 5 ) );
		self::assertSame( '😀', RecordName::fit( '😀😀', 7 ), 'Four-byte characters too.' );
	}

	public function test_trailing_space_left_by_the_cut_is_trimmed(): void {
		self::assertSame( 'Orders', RecordName::fit( 'Orders to CRM', 7 ) );
	}

	public function test_no_room_leaves_an_empty_name(): void {
		self::assertSame( '', RecordName::fit( 'Orders', 0 ) );
		self::assertSame( '', RecordName::fit( 'é', 1 ) );
	}
}
