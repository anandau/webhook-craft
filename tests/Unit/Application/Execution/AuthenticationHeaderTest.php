<?php
/**
 * Tests for authentication headers.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Application\Execution;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Application\Execution\AuthenticationHeader;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRecord;

/**
 * The header each credential type adds when sending (ARCHITECTURE.md §10). Synthetic values.
 *
 * @covers \WPVibes\WebhookCraft\Application\Execution\AuthenticationHeader
 */
final class AuthenticationHeaderTest extends TestCase {

	/**
	 * A credential record.
	 *
	 * @param CredentialType       $type          Type.
	 * @param array<string, mixed> $public_config Public configuration.
	 */
	private static function credential( CredentialType $type, array $public_config = array() ): CredentialRecord {
		return new CredentialRecord( 7, '7b4c3a10-1111-4222-8333-944455556666', 'Synthetic', $type, $public_config, '2026-12-16 06:00:00', '2026-12-16 06:00:00', null );
	}

	public function test_each_type_builds_its_header(): void {
		self::assertSame( array( 'Authorization', 'Bearer synthetic-token' ), AuthenticationHeader::for( self::credential( CredentialType::BEARER ), array( 'token' => 'synthetic-token' ) ) );
		self::assertSame(
			array( 'Authorization', 'Basic dXNlcjpwQHNzOndvcmQ=' ),
			AuthenticationHeader::for(
				self::credential( CredentialType::BASIC ),
				array(
					'username' => 'user',
					'password' => 'p@ss:word',
				)
			)
		);
		self::assertSame( array( 'X-Api-Key', 'synthetic-key' ), AuthenticationHeader::for( self::credential( CredentialType::API_KEY_HEADER, array( 'header' => 'X-Api-Key' ) ), array( 'value' => 'synthetic-key' ) ) );
	}

	public function test_a_missing_member_is_an_error_not_an_empty_header(): void {
		foreach (
			array(
				array( self::credential( CredentialType::BEARER ), array() ),
				array( self::credential( CredentialType::BASIC ), array( 'username' => 'user' ) ),
				array( self::credential( CredentialType::API_KEY_HEADER ), array( 'value' => 'synthetic-key' ) ),
			) as $case
		) {
			try {
				AuthenticationHeader::for( $case[0], $case[1] );
				self::fail( 'A header was built.' );
			} catch ( \RuntimeException $e ) {
				self::assertSame( 'webhook_craft_credential_unreadable', $e->getMessage() );
			}
		}
	}
}
