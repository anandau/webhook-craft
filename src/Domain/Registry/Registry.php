<?php
/**
 * Registry of trusted extensions.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * Holds one kind of extension (triggers, transformers, operators, ...) keyed by stable ID.
 *
 * Lifecycle (ARCHITECTURE.md §5.1): built-in and third-party registrations happen during
 * bootstrap, then the registry is frozen for the rest of the request. Duplicate IDs and
 * registrations of the wrong kind are rejected. Iteration order is sorted by ID so catalog
 * output is deterministic.
 *
 * @template T of RegistrableInterface
 */
final class Registry {

	/**
	 * Registered entries keyed by stable ID.
	 *
	 * @var array<string, T>
	 */
	private array $entries = array();

	/**
	 * Whether registration is closed.
	 *
	 * @var bool
	 */
	private bool $frozen = false;

	/**
	 * Constructor.
	 *
	 * @param string $accepts Interface every entry must implement.
	 *
	 * @phpstan-param class-string<T> $accepts
	 */
	public function __construct( private readonly string $accepts ) {
	}

	/**
	 * Interface every entry implements.
	 *
	 * @return class-string<T>
	 */
	public function accepts(): string {
		return $this->accepts;
	}

	/**
	 * Registers an entry.
	 *
	 * @param RegistrableInterface $entry Entry.
	 * @throws RegistryException When frozen, of the wrong kind, or the ID is a duplicate.
	 */
	public function register( RegistrableInterface $entry ): void {
		if ( ! $entry instanceof $this->accepts ) {
			throw RegistryException::because( 'webhook_craft_registry_wrong_kind' );
		}

		// The entry's own code runs here, and may register, or close registration, in turn.
		// So the frozen and duplicate checks come after it: a nested registration of the same
		// ID makes this one a duplicate, and nothing is added once the registry is frozen.
		$id = $entry->definition()->id();

		if ( $this->frozen ) {
			throw RegistryException::because( 'webhook_craft_registry_frozen' );
		}

		if ( isset( $this->entries[ $id ] ) ) {
			throw RegistryException::because( 'webhook_craft_registry_duplicate_id' );
		}

		/**
		 * Narrowed by the instanceof check above.
		 *
		 * @var T $entry
		 */
		$this->entries[ $id ] = $entry;
	}

	/**
	 * Closes registration for the rest of the request. Idempotent.
	 */
	public function freeze(): void {
		$this->frozen = true;
	}

	/**
	 * Whether registration is closed.
	 */
	public function is_frozen(): bool {
		return $this->frozen;
	}

	/**
	 * Whether an ID is registered.
	 *
	 * @param string $id Stable ID.
	 */
	public function has( string $id ): bool {
		return isset( $this->entries[ $id ] );
	}

	/**
	 * Returns a registered entry.
	 *
	 * @param string $id Stable ID.
	 * @return T
	 * @throws RegistryException When the ID is unknown.
	 */
	public function get( string $id ): RegistrableInterface {
		if ( ! isset( $this->entries[ $id ] ) ) {
			throw RegistryException::because( 'webhook_craft_registry_unknown_id' );
		}

		return $this->entries[ $id ];
	}

	/**
	 * All entries sorted by stable ID.
	 *
	 * @return list<T>
	 */
	public function all(): array {
		$entries = $this->entries;
		ksort( $entries, SORT_STRING );

		return array_values( $entries );
	}

	/**
	 * Catalog projection of every definition, sorted by stable ID.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function catalog(): array {
		return array_map(
			static fn ( RegistrableInterface $entry ): array => $entry->definition()->to_array(),
			$this->all()
		);
	}
}
