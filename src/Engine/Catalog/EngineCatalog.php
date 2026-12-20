<?php
/**
 * Engine catalog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Catalog;

use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Domain\Registry\TriggerDefinition;

/**
 * Read-only view of the frozen registries the engine validates and evaluates against.
 */
final class EngineCatalog {

	/**
	 * Field index.
	 *
	 * @var FieldCatalog
	 */
	private readonly FieldCatalog $fields;

	/**
	 * Constructor.
	 *
	 * @param Registry $triggers     Frozen trigger registry.
	 * @param Registry $providers    Frozen provider registry.
	 * @param Registry $transformers Frozen transformer registry.
	 * @param Registry $operators    Frozen operator registry.
	 * @param array    $unavailable  Triggers known to the plugin but unavailable on this site,
	 *                               with the reason code, such as an optional integration's
	 *                               triggers while it is not active (ADR-0025).
	 * @throws RegistryException When a registry is not frozen or holds the wrong kind, or an
	 *                           unavailable trigger is also registered.
	 *
	 * @phpstan-param Registry<TriggerInterface> $triggers
	 * @phpstan-param Registry<DataProviderInterface> $providers
	 * @phpstan-param Registry<TransformerInterface> $transformers
	 * @phpstan-param Registry<ConditionOperatorInterface> $operators
	 * @phpstan-param array<string, string> $unavailable
	 */
	public function __construct(
		private readonly Registry $triggers,
		private readonly Registry $providers,
		private readonly Registry $transformers,
		private readonly Registry $operators,
		private readonly array $unavailable = array()
	) {
		$expected = array(
			array( $triggers, TriggerInterface::class ),
			array( $providers, DataProviderInterface::class ),
			array( $transformers, TransformerInterface::class ),
			array( $operators, ConditionOperatorInterface::class ),
		);

		foreach ( $expected as $pair ) {
			if ( ! $pair[0]->is_frozen() ) {
				throw RegistryException::because( 'webhook_craft_registry_not_frozen' );
			}

			if ( $pair[0]->accepts() !== $pair[1] ) {
				throw RegistryException::because( 'webhook_craft_registry_wrong_kind' );
			}
		}

		foreach ( array_keys( $unavailable ) as $trigger_id ) {
			if ( $triggers->has( (string) $trigger_id ) ) {
				throw RegistryException::because( 'webhook_craft_trigger_both_available_and_not' );
			}
		}

		$this->fields = new FieldCatalog( $providers );
	}

	/**
	 * Why a trigger the plugin knows is unavailable on this site, or null when it is not one
	 * of those (it is then registered, or unknown).
	 *
	 * @param string $trigger_id Trigger ID.
	 */
	public function unavailable_reason( string $trigger_id ): ?string {
		return $this->unavailable[ $trigger_id ] ?? null;
	}

	/**
	 * The unavailable triggers with their reasons, sorted by ID.
	 *
	 * @return list<array{id: string, reason: string}>
	 */
	public function unavailable_triggers(): array {
		$list = array();
		foreach ( $this->unavailable as $id => $reason ) {
			$list[] = array(
				'id'     => (string) $id,
				'reason' => $reason,
			);
		}
		usort( $list, static fn ( array $a, array $b ): int => strcmp( $a['id'], $b['id'] ) );

		return $list;
	}

	/**
	 * Every definition, for clients that build flows (ARCHITECTURE.md §13 `GET /catalog`,
	 * §21.1). Each list is sorted by stable ID.
	 *
	 * @return array{triggers: list<array<string, mixed>>, providers: list<array<string, mixed>>, transformers: list<array<string, mixed>>, operators: list<array<string, mixed>>}
	 */
	public function to_array(): array {
		return array(
			'triggers'     => $this->triggers->catalog(),
			'providers'    => $this->providers->catalog(),
			'transformers' => $this->transformers->catalog(),
			'operators'    => $this->operators->catalog(),
		);
	}

	/**
	 * Trigger definition, if registered.
	 *
	 * @param string $trigger_id Trigger ID.
	 */
	public function trigger( string $trigger_id ): ?TriggerDefinition {
		if ( ! $this->triggers->has( $trigger_id ) ) {
			return null;
		}

		return $this->triggers->get( $trigger_id )->definition();
	}

	/**
	 * Root field index.
	 */
	public function fields(): FieldCatalog {
		return $this->fields;
	}

	/**
	 * Transformer, if registered.
	 *
	 * @param string $transformer_id Transformer ID.
	 */
	public function transformer( string $transformer_id ): ?TransformerInterface {
		return $this->transformers->has( $transformer_id ) ? $this->transformers->get( $transformer_id ) : null;
	}

	/**
	 * Condition operator, if registered.
	 *
	 * @param string $operator_id Operator ID.
	 */
	public function operator( string $operator_id ): ?ConditionOperatorInterface {
		return $this->operators->has( $operator_id ) ? $this->operators->get( $operator_id ) : null;
	}
}
