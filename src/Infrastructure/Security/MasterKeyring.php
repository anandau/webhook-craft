<?php
/**
 * Master keyring.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Security;

/**
 * The external master keys (ADR-0002, ADR-0015): the current key, which encrypts, and an
 * optional previous key, which only decrypts while records are re-encrypted after a
 * rotation (decision D13).
 *
 * - Both come from a PHP constant or, when the constant is not defined, an environment
 *   variable: `WEBHOOK_CRAFT_MASTER_KEY` and `WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS`. Each is 32
 *   random bytes, base64 encoded. There is no database or salt fallback.
 * - Records never use a master key directly. Each key yields a derived encryption key, a
 *   derived data-subject hashing key (ADR-0028) and a public key ID (all keyed BLAKE2b with
 *   fixed, distinct labels), so the ID stored next to a ciphertext reveals nothing about the
 *   key, and a subject hash cannot be computed without the master key.
 * - Nothing here is ever printed, logged or returned to a browser; status reports only
 *   `ready`, `missing` or `malformed`.
 */
final class MasterKeyring {

	public const CURRENT_NAME  = 'WEBHOOK_CRAFT_MASTER_KEY';
	public const PREVIOUS_NAME = 'WEBHOOK_CRAFT_MASTER_KEY_PREVIOUS';

	private const ID_LABEL  = 'webhook_craft:key-id:v1';
	private const KEY_LABEL = 'webhook_craft:vault-key:v1';

	private const SUBJECT_LABEL = 'webhook_craft:subject-key:v1';

	/**
	 * Derived data-subject hashing keys by key ID.
	 *
	 * @var array<string, string>
	 */
	private array $subject_keys = array();

	/**
	 * Derived encryption keys by key ID, current first.
	 *
	 * @var array<string, string>
	 */
	private array $keys = array();

	/**
	 * Current key ID, when the current key is ready.
	 *
	 * @var string|null
	 */
	private ?string $current_id = null;

	/**
	 * Previous key ID, when the previous key is ready.
	 *
	 * @var string|null
	 */
	private ?string $previous_id = null;

	/**
	 * Status of the current key.
	 *
	 * @var string
	 */
	private string $current_status;

	/**
	 * Status of the previous key.
	 *
	 * @var string
	 */
	private string $previous_status;

	/**
	 * Constructor.
	 *
	 * @param string|null $current  Configured current key (base64), or null.
	 * @param string|null $previous Configured previous key (base64), or null.
	 */
	public function __construct( ?string $current, ?string $previous = null ) {
		$this->current_status  = MasterKeyReadiness::evaluate( $current );
		$this->previous_status = MasterKeyReadiness::evaluate( $previous );

		if ( MasterKeyReadiness::READY === $this->current_status && null !== $current ) {
			$this->current_id = $this->add( $current );
		}

		if ( MasterKeyReadiness::READY === $this->previous_status && null !== $previous ) {
			$this->previous_id = $this->add( $previous );
		}
	}

	/**
	 * The keyring configured for this site.
	 */
	public static function from_environment(): self {
		return new self( self::configured( self::CURRENT_NAME ), self::configured( self::PREVIOUS_NAME ) );
	}

	/**
	 * Status of the current key: `ready`, `missing` or `malformed`.
	 */
	public function status(): string {
		return $this->current_status;
	}

	/**
	 * Status of the previous key: `ready`, `missing` (not configured) or `malformed`.
	 */
	public function previous_status(): string {
		return $this->previous_status;
	}

	/**
	 * Whether records can be encrypted.
	 */
	public function is_ready(): bool {
		return null !== $this->current_id;
	}

	/**
	 * ID of the current key, or null when it is not ready.
	 */
	public function current_id(): ?string {
		return $this->current_id;
	}

	/**
	 * ID of the previous key, or null when it is not ready. Public, like every key ID.
	 */
	public function previous_id(): ?string {
		return $this->previous_id;
	}

	/**
	 * The derived encryption key for an ID, or null when no configured key has that ID.
	 *
	 * @param string $id Key ID.
	 */
	public function key( string $id ): ?string {
		return $this->keys[ $id ] ?? null;
	}

	/**
	 * The derived data-subject hashing key for an ID, or null when no configured key has that ID.
	 *
	 * @param string $id Key ID.
	 */
	public function subject_key( string $id ): ?string {
		return $this->subject_keys[ $id ] ?? null;
	}

	/**
	 * Adds a key and returns its ID. A previous key equal to the current one is the same entry.
	 *
	 * @param string $configured Base64 key, already checked as ready.
	 */
	private function add( string $configured ): string {
		$master = (string) MasterKeyReadiness::decode( $configured );

		$id      = bin2hex( sodium_crypto_generichash( self::ID_LABEL, $master, SODIUM_CRYPTO_GENERICHASH_BYTES_MIN ) );
		$derived = sodium_crypto_generichash( self::KEY_LABEL, $master, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES );
		$subject = sodium_crypto_generichash( self::SUBJECT_LABEL, $master, SODIUM_CRYPTO_GENERICHASH_BYTES );

		MasterKeyReadiness::wipe( $master );

		if ( ! isset( $this->keys[ $id ] ) ) {
			$this->keys[ $id ]         = $derived;
			$this->subject_keys[ $id ] = $subject;
		}

		return $id;
	}

	/**
	 * A configured value: the constant when defined, else the environment variable.
	 *
	 * @param string $name Constant and environment variable name.
	 */
	private static function configured( string $name ): ?string {
		if ( defined( $name ) ) {
			$value = constant( $name );

			return is_string( $value ) ? $value : '';
		}

		$value = getenv( $name );

		return false === $value ? null : $value;
	}
}
