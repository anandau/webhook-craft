<?php
/**
 * Built-in catalog.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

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
	 */
	public static function create( PostPublished $post_published ): EngineCatalog {
		$triggers = new Registry( TriggerInterface::class );
		$triggers->register( $post_published );
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		foreach ( array( new EventProvider(), new SiteProvider(), new PostProvider() ) as $provider ) {
			$providers->register( $provider );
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
