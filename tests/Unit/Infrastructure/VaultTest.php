<?php
/**
 * Vault tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyReadiness;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * Authenticated encryption, context binding and key rotation (ADR-0015, decision D13).
 */
final class VaultTest extends TestCase {

	/**
	 * A random base64 key, as an operator would provision it.
	 */
	private static function key(): string {
		return sodium_bin2base64( random_bytes( 32 ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * The failure code of a callback.
	 *
	 * @param callable $callback Callback expected to fail.
	 */
	private static function failure( callable $callback ): string {
		try {
			$callback();
		} catch ( VaultException $e ) {
			return $e->getMessage();
		}

		return 'no failure';
	}

	public function test_round_trip_with_a_fresh_nonce_each_time(): void {
		$vault = new Vault( new MasterKeyring( self::key() ) );

		$first  = $vault->encrypt( 'https://example.com/hooks/secret-path', 'flow:a:draft' );
		$second = $vault->encrypt( 'https://example.com/hooks/secret-path', 'flow:a:draft' );

		self::assertNotSame( $first, $second, 'Every record gets its own nonce.' );
		self::assertStringNotContainsString( 'secret-path', $first );
		self::assertMatchesRegularExpression( '/^wcv1\.[0-9a-f]{32}\.[A-Za-z0-9_-]+$/D', $first );
		self::assertSame( 'https://example.com/hooks/secret-path', $vault->decrypt( $first, 'flow:a:draft' ) );
		self::assertSame( '', $vault->decrypt( $vault->encrypt( '', 'c' ), 'c' ), 'Empty plaintext is a value too.' );
		self::assertTrue( $vault->is_current( $first ) );
	}

	public function test_ciphertexts_are_bound_to_their_context(): void {
		$vault  = new Vault( new MasterKeyring( self::key() ) );
		$sealed = $vault->encrypt( 'token', 'credential:one:secret' );

		self::assertSame( VaultException::DECRYPT_FAILED, self::failure( static fn () => $vault->decrypt( $sealed, 'credential:two:secret' ) ) );
	}

	public function test_tampering_and_malformed_values_fail_closed(): void {
		$vault  = new Vault( new MasterKeyring( self::key() ) );
		$sealed = $vault->encrypt( 'token', 'c' );

		$payload  = explode( '.', $sealed )[2];
		$flipped  = 'A' === $payload[10] ? 'B' : 'A';
		$tampered = substr( $sealed, 0, -strlen( $payload ) ) . substr_replace( $payload, $flipped, 10, 1 );
		self::assertSame( VaultException::DECRYPT_FAILED, self::failure( static fn () => $vault->decrypt( $tampered, 'c' ) ) );

		foreach ( array( '', 'token', 'wcv1..abc', 'wcv2.0123456789abcdef.AAAA', 'wcv1.0123456789abcdef.AA', 'wcv1.0123456789ABCDEF.' . str_repeat( 'A', 60 ), 'wcv1.0123456789abcdef.' . str_repeat( 'A', 60 ) . '=' ) as $malformed ) {
			self::assertSame( VaultException::MALFORMED, self::failure( static fn () => $vault->decrypt( $malformed, 'c' ) ), $malformed );
		}
	}

	public function test_a_key_id_cannot_be_swapped(): void {
		$current  = self::key();
		$previous = self::key();
		$old      = new Vault( new MasterKeyring( $previous ) );
		$sealed   = $old->encrypt( 'token', 'c' );

		$both      = new MasterKeyring( $current, $previous );
		$relabeled = Vault::key_prefix( (string) $both->current_id() ) . explode( '.', $sealed )[2];

		self::assertSame( VaultException::DECRYPT_FAILED, self::failure( static fn () => ( new Vault( $both ) )->decrypt( $relabeled, 'c' ) ) );
	}

	public function test_without_a_ready_key_nothing_is_encrypted_or_decrypted(): void {
		$sealed = ( new Vault( new MasterKeyring( self::key() ) ) )->encrypt( 'token', 'c' );

		foreach ( array( null, '', 'not base64!', sodium_bin2base64( random_bytes( 16 ), SODIUM_BASE64_VARIANT_ORIGINAL ) ) as $configured ) {
			$vault = new Vault( new MasterKeyring( $configured ) );

			self::assertFalse( $vault->is_ready() );
			self::assertSame( VaultException::UNAVAILABLE, self::failure( static fn () => $vault->encrypt( 'token', 'c' ) ) );
			self::assertSame( VaultException::KEY_UNKNOWN, self::failure( static fn () => $vault->decrypt( $sealed, 'c' ) ) );
			self::assertFalse( $vault->is_current( $sealed ) );
		}

		self::assertSame( VaultException::KEY_UNKNOWN, self::failure( static fn () => ( new Vault( new MasterKeyring( self::key() ) ) )->decrypt( $sealed, 'c' ) ), 'A wrong key fails closed.' );
	}

	public function test_rotation_decrypts_with_the_previous_key_and_reseals_with_the_current_one(): void {
		$old_key = self::key();
		$new_key = self::key();
		$sealed  = ( new Vault( new MasterKeyring( $old_key ) ) )->encrypt( 'token', 'credential:x:secret' );

		$rotating = new Vault( new MasterKeyring( $new_key, $old_key ) );
		self::assertSame( 'token', $rotating->decrypt( $sealed, 'credential:x:secret' ) );
		self::assertFalse( $rotating->is_current( $sealed ) );

		$resealed = $rotating->reseal( $sealed, 'credential:x:secret' );
		self::assertTrue( $rotating->is_current( $resealed ) );

		$after = new Vault( new MasterKeyring( $new_key ) );
		self::assertSame( 'token', $after->decrypt( $resealed, 'credential:x:secret' ), 'Once resealed, the previous key can be removed.' );
		self::assertSame( VaultException::KEY_UNKNOWN, self::failure( static fn () => $after->decrypt( $sealed, 'credential:x:secret' ) ) );
	}

	public function test_subject_hashes_are_keyed_and_tried_under_both_keys_during_a_rotation(): void {
		$old_key = self::key();
		$new_key = self::key();
		$old     = new Vault( new MasterKeyring( $old_key ) );
		$new     = new Vault( new MasterKeyring( $new_key ) );
		$both    = new Vault( new MasterKeyring( $new_key, $old_key ) );

		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $old->subject_ref( 'user:7' ) );
		self::assertSame( $old->subject_ref( 'user:7' ), $old->subject_ref( 'user:7' ), 'Equal identities, equal hashes.' );
		self::assertNotSame( $old->subject_ref( 'user:7' ), $old->subject_ref( 'user:8' ) );
		self::assertNotSame( $old->subject_ref( 'user:7' ), $new->subject_ref( 'user:7' ), 'The hash depends on the master key.' );
		self::assertNotSame( hash( 'sha256', 'user:7' ), $old->subject_ref( 'user:7' ), 'It is not a plain hash anyone could compute.' );
		self::assertSame( array( $new->subject_ref( 'user:7' ), $old->subject_ref( 'user:7' ) ), $both->subject_refs( 'user:7' ) );
		self::assertSame( array( $new->subject_ref( 'user:7' ) ), $new->subject_refs( 'user:7' ) );

		$none = new Vault( new MasterKeyring( null ) );
		self::assertSame( array(), $none->subject_refs( 'user:7' ) );
		self::assertSame( VaultException::UNAVAILABLE, self::failure( static fn () => $none->subject_ref( 'user:7' ) ) );
	}

	public function test_keyring_reports_status_without_exposing_keys(): void {
		$key     = self::key();
		$keyring = new MasterKeyring( $key, 'short' );

		self::assertSame( MasterKeyReadiness::READY, $keyring->status() );
		self::assertSame( MasterKeyReadiness::MALFORMED, $keyring->previous_status() );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/D', (string) $keyring->current_id() );
		self::assertSame( ( new MasterKeyring( $key ) )->current_id(), $keyring->current_id(), 'Key IDs are stable for a key.' );
		self::assertStringNotContainsString( bin2hex( sodium_base642bin( $key, SODIUM_BASE64_VARIANT_ORIGINAL ) ), (string) $keyring->current_id() );
		self::assertSame( MasterKeyReadiness::MISSING, ( new MasterKeyring( null ) )->status() );
		self::assertNull( ( new MasterKeyring( null ) )->current_id() );
	}
}
