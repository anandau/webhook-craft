<?php
/**
 * Built-in catalog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Application\Preview\FixtureProvider;
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Condition\CoreOperators;
use WPVibes\WebhookCraft\Engine\Transform\CoreTransformers;

/**
 * The catalog of this site: the triggers and providers of a `TriggerSet` (WordPress always,
 * WooCommerce when available, ADR-0025), the core transformers and operators. Frozen.
 */
final class BuiltinCatalog {

	/**
	 * Builds the catalog.
	 *
	 * @param TriggerSet $set     Triggers and providers.
	 * @param array      $samples For a synthetic preview: field values by provider ID. Those
	 *                            providers answer from the sample and read nothing from the
	 *                            site (ADR-0019).
	 * @phpstan-param array<string, array<string, \WPVibes\WebhookCraft\Domain\Data\DataValue>> $samples
	 */
	public static function create( TriggerSet $set, array $samples = array() ): EngineCatalog {
		$triggers = new Registry( TriggerInterface::class );
		foreach ( $set->triggers as $trigger ) {
			$triggers->register( $trigger );
		}
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		foreach ( $set->providers as $provider ) {
			$values = $samples[ $provider->definition()->id() ] ?? null;
			$providers->register( null === $values ? $provider : new FixtureProvider( $provider, $values ) );
		}
		$providers->freeze();

		$transformers = new Registry( TransformerInterface::class );
		foreach ( CoreTransformers::all() as $transformer ) {
			$transformers->register( $transformer );
		}
		$transformers->freeze();

		$operators = new Registry( ConditionOperatorInterface::class );
		foreach ( CoreOperators::all() as $operator ) {
			$operators->register( $operator );
		}
		$operators->freeze();

		return new EngineCatalog( $triggers, $providers, $transformers, $operators, $set->unavailable );
	}
}
