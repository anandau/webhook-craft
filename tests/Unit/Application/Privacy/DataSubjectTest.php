<?php
/**
 * Data subject identities.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Application\Privacy;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Application\Privacy\DataSubject;

/**
 * Identities are normalized, so the same person is found however the address was typed.
 */
final class DataSubjectTest extends TestCase {

	public function test_identities_are_normalized_and_checked(): void {
		self::assertSame( 'user:12', DataSubject::user( 12 ) );
		self::assertNull( DataSubject::user( 0 ) );
		self::assertSame( 'email:guest@example.test', DataSubject::email( '  Guest@Example.TEST ' ) );
		self::assertNull( DataSubject::email( '' ) );
		self::assertNull( DataSubject::email( 'not-an-address' ) );
		self::assertNull( DataSubject::email( str_repeat( 'a', 250 ) . '@b.test' ) );

		self::assertTrue( DataSubject::is_identity( 'user:12' ) );
		self::assertTrue( DataSubject::is_identity( 'email:guest@example.test' ) );
		self::assertFalse( DataSubject::is_identity( 'user:0' ) );
		self::assertFalse( DataSubject::is_identity( 'email:Guest@example.test' ), 'Only normalized addresses.' );
		self::assertFalse( DataSubject::is_identity( 'guest@example.test' ) );
	}
}
