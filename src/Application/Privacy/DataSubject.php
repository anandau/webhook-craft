<?php
/**
 * Data subject identities.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Privacy;

/**
 * The normalized identity of the person a delivery's data is about (decision D68, ADR-0028):
 * `user:<ID>` for a registered user, `email:<address>` for a guest. The identity is never
 * stored in clear: a delivery keeps its keyed hash and the vault-encrypted identity.
 */
final class DataSubject {

	/**
	 * A registered user's identity, or null for no user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function user( int $user_id ): ?string {
		return $user_id > 0 ? 'user:' . $user_id : null;
	}

	/**
	 * A guest's identity from an email address, or null when it is not an address. The
	 * address is trimmed and lowercased, so the same guest is found however it was typed.
	 *
	 * @param string $email Email address.
	 */
	public static function email( string $email ): ?string {
		$email = strtolower( trim( $email ) );

		return '' === $email || ! str_contains( $email, '@' ) || strlen( $email ) > 254 ? null : 'email:' . $email;
	}

	/**
	 * Whether a value is an identity this class produces.
	 *
	 * @param string $identity Value.
	 */
	public static function is_identity( string $identity ): bool {
		return 1 === preg_match( '/^user:[1-9][0-9]*\z/', $identity ) || ( str_starts_with( $identity, 'email:' ) && null !== self::email( substr( $identity, 6 ) ) && 'email:' . strtolower( trim( substr( $identity, 6 ) ) ) === $identity );
	}
}
