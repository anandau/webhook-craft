<?php
/**
 * Catalog of the real core transformers and operators.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Support;

use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Condition\CoreOperators;
use WPVibes\WebhookCraft\Engine\Transform\CoreTransformers;

/**
 * An engine catalog with the shipped transformers and operators and no triggers or providers,
 * plus optional extra transformers for pipeline tests.
 */
final class CoreCatalog {

	/**
	 * Builds the catalog.
	 *
	 * @param array $extra_transformers Additional transformers.
	 *
	 * @phpstan-param list<TransformerInterface> $extra_transformers
	 */
	public static function create( array $extra_transformers = array() ): EngineCatalog {
		$triggers = new Registry( TriggerInterface::class );
		$triggers->freeze();

		$providers = new Registry( DataProviderInterface::class );
		$providers->freeze();

		$transformers = new Registry( TransformerInterface::class );
		foreach ( array_merge( CoreTransformers::all(), $extra_transformers ) as $transformer ) {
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
