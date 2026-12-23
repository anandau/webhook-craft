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
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\SiteProvider;

/**
 * The catalog of this site: the triggers and providers of a `TriggerSet` (WordPress always,
 * WooCommerce when available, ADR-0025), the core transformers and operators. Frozen.
 */
final class BuiltinCatalog {

	/**
	 * Providers that read only the event envelope, never the site; an isolated catalog keeps
	 * them.
	 */
	private const ENVELOPE_PROVIDERS = array( 'event' );

	/**
	 * Builds the catalog.
	 *
	 * @param TriggerSet $set     Triggers and providers.
	 * @param array      $samples For a synthetic preview: field values by provider ID. Those
	 *                            providers answer from the sample and read nothing from the
	 *                            site (ADR-0019).
	 * @param bool       $isolated Whether no provider may read the site (the agent tools,
	 *                             ADR-0029): a provider the sample does not cover answers from
	 *                             synthetic site values (`site`) or not at all, instead of
	 *                             reading the site. Only envelope providers keep their own.
	 * @phpstan-param array<string, array<string, \WPVibes\WebhookCraft\Domain\Data\DataValue>> $samples
	 */
	public static function create( TriggerSet $set, array $samples = array(), bool $isolated = false ): EngineCatalog {
		if ( $isolated ) {
			$samples += array( 'site' => SiteProvider::sample() );
		}

		$triggers = new Registry( TriggerInterface::class );
		foreach ( $set->triggers as $trigger ) {
			$triggers->register( $trigger );
		}
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		foreach ( $set->providers as $provider ) {
			$id     = $provider->definition()->id();
			$values = $samples[ $id ] ?? ( $isolated && ! in_array( $id, self::ENVELOPE_PROVIDERS, true ) ? array() : null );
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
