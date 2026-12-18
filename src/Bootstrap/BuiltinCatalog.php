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
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\EventProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\PostProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\SiteProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;

/**
 * The catalog the plugin ships in checkpoint 2B: the `wp.post.published` trigger, the
 * event, site and post providers, and the core transformers and operators. Frozen.
 */
final class BuiltinCatalog {

	/**
	 * Builds the catalog.
	 *
	 * @param PostPublished $post_published The post published trigger.
	 * @param array         $samples        For a synthetic preview: field values by provider
	 *                                      ID. Those providers answer from the sample and read
	 *                                      nothing from the site (ADR-0019).
	 * @phpstan-param array<string, array<string, \WPVibes\WebhookCraft\Domain\Data\DataValue>> $samples
	 */
	public static function create( PostPublished $post_published, array $samples = array() ): EngineCatalog {
		$triggers = new Registry( TriggerInterface::class );
		$triggers->register( $post_published );
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		foreach ( array( new EventProvider(), new SiteProvider(), new PostProvider() ) as $provider ) {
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

		return new EngineCatalog( $triggers, $providers, $transformers, $operators );
	}
}
