<?php
/**
 * Credential rules tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Credential;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Credential\CredentialRules;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;

/**
 * Public configuration and secret rules per credential type (ARCHITECTURE.md §10).
 */
final class CredentialRulesTest extends TestCase {

	/**
	 * A basic secret.
	 *
	 * @param string $username Username.
	 * @param string $password Password.
	 * @return array<string, string>
	 */
	private static function basic( string $username, string $password ): array {
		return array(
			'username' => $username,
			'password' => $password,
		);
	}

	public function test_valid_parts_for_each_type(): void {
		self::assertNull( CredentialRules::public_config_error( CredentialType::BEARER, array() ) );
		self::assertNull( CredentialRules::secret_error( CredentialType::BEARER, array( 'token' => 'abc.DEF-123_~+/=' ) ) );
		self::assertNull( CredentialRules::secret_error( CredentialType::BASIC, self::basic( 'rāmesh', 'p:ss wörd' ) ) );
		self::assertNull( CredentialRules::public_config_error( CredentialType::API_KEY_HEADER, array( 'header' => 'X-Api-Key' ) ) );
		self::assertNull( CredentialRules::secret_error( CredentialType::API_KEY_HEADER, array( 'value' => 'key with inner space' ) ) );
	}

	public function test_members_must_match_exactly(): void {
		self::assertSame( 'webhook_craft_credential_config_invalid', CredentialRules::public_config_error( CredentialType::BEARER, array( 'header' => 'X-Key' ) ) );
		self::assertSame( 'webhook_craft_credential_config_invalid', CredentialRules::public_config_error( CredentialType::API_KEY_HEADER, array() ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BASIC, array_reverse( self::basic( 'u', 'p' ) ) ), 'Order is part of the shape.' );

		$extra = array(
			'token' => 't',
			'extra' => 'x',
		);
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BEARER, $extra ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BEARER, array( 'token' => 1 ) ) );
	}

	public function test_secrets_cannot_inject_header_text(): void {
		foreach ( array( '', "a\r\nX-Evil: 1", "a\n", "a\0", ' leading', 'trailing ', "tab\there", 'non-ascïi', str_repeat( 'a', CredentialRules::MAX_SECRET_BYTES + 1 ) ) as $value ) {
			self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BEARER, array( 'token' => $value ) ), (string) json_encode( $value ) );
			self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::API_KEY_HEADER, array( 'value' => $value ) ) );
		}

		self::assertNull( CredentialRules::secret_error( CredentialType::BEARER, array( 'token' => str_repeat( 'a', CredentialRules::MAX_SECRET_BYTES ) ) ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BASIC, self::basic( 'a:b', 'p' ) ), 'A colon would split the username.' );
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BASIC, self::basic( 'u', "p\r\n" ) ) );
		self::assertSame( 'webhook_craft_credential_secret_invalid', CredentialRules::secret_error( CredentialType::BASIC, self::basic( "\xC3", 'p' ) ), 'Invalid UTF-8.' );
	}

	public function test_header_names_are_tokens_and_not_reserved(): void {
		foreach ( array( '', 'X Api', "X-Key\r\n", 'X:Key', str_repeat( 'a', 65 ) ) as $header ) {
			self::assertSame( 'webhook_craft_credential_header_invalid', CredentialRules::public_config_error( CredentialType::API_KEY_HEADER, array( 'header' => $header ) ), (string) json_encode( $header ) );
		}

		foreach ( array( 'Authorization', 'host', 'Content-Length', 'Transfer-Encoding', 'X-Webhook-Craft-Delivery-Id', 'Idempotency-Key', 'Cookie' ) as $header ) {
			self::assertSame( 'webhook_craft_credential_header_reserved', CredentialRules::public_config_error( CredentialType::API_KEY_HEADER, array( 'header' => $header ) ), $header );
		}

		self::assertSame( 'webhook_craft_credential_header_invalid', CredentialRules::public_config_error( CredentialType::API_KEY_HEADER, array( 'header' => 7 ) ) );
	}
}
