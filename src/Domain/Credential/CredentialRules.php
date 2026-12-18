<?php
/**
 * Credential rules.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Credential;

/**
 * The rules for each credential type's parts (ARCHITECTURE.md §10).
 *
 * - `bearer`: secret `{token}`.
 * - `basic`: secret `{username, password}`.
 * - `api_key_header`: public `{header}`, secret `{value}`.
 *
 * Public configuration is stored in plain text and may be shown to authorized admins; the
 * secret is only ever stored encrypted. Query-string keys are deliberately not supported
 * (they leak into logs). Values that become header text are limited to visible ASCII and
 * space, so they can never inject CR, LF or other control characters.
 */
final class CredentialRules {

	/**
	 * Bytes allowed in one secret value.
	 */
	public const MAX_SECRET_BYTES = 4096;

	/**
	 * Headers a credential may never set: transport-managed, hop-by-hop, authentication
	 * already covered by other types, and the plugin's own identifiers.
	 */
	private const RESERVED_HEADERS = array(
		'authorization',
		'proxy-authorization',
		'cookie',
		'host',
		'content-length',
		'content-type',
		'connection',
		'keep-alive',
		'transfer-encoding',
		'te',
		'trailer',
		'upgrade',
		'expect',
		'idempotency-key',
		'x-webhook-craft-delivery-id',
		'x-webhook-craft-event-id',
	);

	/**
	 * The secret members a type requires, in order.
	 *
	 * @param CredentialType $type Type.
	 * @return list<string>
	 */
	public static function secret_members( CredentialType $type ): array {
		return match ( $type ) {
			CredentialType::BEARER         => array( 'token' ),
			CredentialType::BASIC          => array( 'username', 'password' ),
			CredentialType::API_KEY_HEADER => array( 'value' ),
		};
	}

	/**
	 * The public members a type requires, in order.
	 *
	 * @param CredentialType $type Type.
	 * @return list<string>
	 */
	public static function public_members( CredentialType $type ): array {
		return CredentialType::API_KEY_HEADER === $type ? array( 'header' ) : array();
	}

	/**
	 * The first problem with a public configuration, or null when it is valid.
	 *
	 * @param CredentialType $type   Type.
	 * @param array<mixed>   $config Public configuration.
	 */
	public static function public_config_error( CredentialType $type, array $config ): ?string {
		if ( array_keys( $config ) !== self::public_members( $type ) ) {
			return 'webhook_craft_credential_config_invalid';
		}

		if ( CredentialType::API_KEY_HEADER === $type ) {
			$header = $config['header'];
			if ( ! is_string( $header ) || 1 !== preg_match( '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,64}$/D', $header ) ) {
				return 'webhook_craft_credential_header_invalid';
			}

			if ( in_array( strtolower( $header ), self::RESERVED_HEADERS, true ) ) {
				return 'webhook_craft_credential_header_reserved';
			}
		}

		return null;
	}

	/**
	 * The first problem with a secret, or null when it is valid.
	 *
	 * @param CredentialType $type   Type.
	 * @param array<mixed>   $secret Secret members.
	 */
	public static function secret_error( CredentialType $type, array $secret ): ?string {
		if ( array_keys( $secret ) !== self::secret_members( $type ) ) {
			return 'webhook_craft_credential_secret_invalid';
		}

		foreach ( $secret as $member => $value ) {
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > self::MAX_SECRET_BYTES ) {
				return 'webhook_craft_credential_secret_invalid';
			}

			// Basic credentials are base64-encoded before they reach a header, so any UTF-8
			// text without control characters is safe; a colon would split the username.
			$valid = CredentialType::BASIC === $type
				? 1 === preg_match( '/^[^\p{Cc}]+$/Du', $value ) && ( 'password' === $member || ! str_contains( $value, ':' ) )
				: 1 === preg_match( '/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/D', $value );

			if ( ! $valid ) {
				return 'webhook_craft_credential_secret_invalid';
			}
		}

		return null;
	}
}
