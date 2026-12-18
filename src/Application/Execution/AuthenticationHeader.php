<?php
/**
 * Authentication header.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRecord;

/**
 * The header a credential adds when sending (ARCHITECTURE.md §10): attached for each attempt
 * from the credential's current secret, so a rotated secret applies to queued retries.
 */
final class AuthenticationHeader {

	/**
	 * Name and value of the header.
	 *
	 * @param CredentialRecord      $credential Credential.
	 * @param array<string, string> $secret     Its decrypted secret.
	 * @return array{string,string}
	 * @throws \RuntimeException When the secret or configuration lacks a member.
	 */
	public static function for( CredentialRecord $credential, array $secret ): array {
		$member = static function ( array $values, string $key ): string {
			if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
				throw new \RuntimeException( 'webhook_craft_credential_unreadable' );
			}

			return $values[ $key ];
		};

		return match ( $credential->type ) {
			CredentialType::BEARER         => array( 'Authorization', 'Bearer ' . $member( $secret, 'token' ) ),
			CredentialType::BASIC          => array( 'Authorization', 'Basic ' . sodium_bin2base64( $member( $secret, 'username' ) . ':' . $member( $secret, 'password' ), SODIUM_BASE64_VARIANT_ORIGINAL ) ),
			CredentialType::API_KEY_HEADER => array( $member( $credential->public_config, 'header' ), $member( $secret, 'value' ) ),
		};
	}
}
