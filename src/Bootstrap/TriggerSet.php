<?php
/**
 * The triggers and providers of this site.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Bootstrap;

use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Providers\OrderProvider;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Samples\OrderSamples;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCancelled;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderCompleted;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderPaid;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderStatusChanged;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderSubmitted;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\CommentProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\EventProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\PostProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\SiteProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Providers\UserProvider;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\CommentSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\UserSamples;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\CommentApproved;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostUpdated;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\UserRegistered;

/**
 * The triggers, providers and synthetic samples of this site: the WordPress ones (post
 * published and updated, user registered, comment approved; ADR-0026) always,
 * and the WooCommerce ones only with WooCommerce 9.0 or later (D55, ADR-0025). Otherwise the
 * order triggers are listed as unavailable with the reason.
 */
final class TriggerSet {

	/**
	 * Constructor.
	 *
	 * @param array<string, TriggerInterface> $triggers    Triggers by ID.
	 * @param array                           $providers   Providers.
	 * @param array<string, string>           $unavailable Unavailable trigger IDs with the reason.
	 *
	 * @phpstan-param list<DataProviderInterface> $providers
	 */
	private function __construct(
		public readonly array $triggers,
		public readonly array $providers,
		public readonly array $unavailable
	) {
	}

	/**
	 * The set for this site.
	 *
	 * @param ClockInterface $clock Clock.
	 */
	public static function for_site( ClockInterface $clock ): self {
		return self::of( self::site_triggers( $clock ), WooCommerceSupport::unavailable_triggers() );
	}

	/**
	 * The triggers available on this site, without reading their definitions: their labels
	 * are translated, so a definition is read only after `init` (WordPress 6.7 and later
	 * reports translations loaded earlier).
	 *
	 * @param ClockInterface $clock Clock.
	 * @return list<TriggerInterface>
	 */
	public static function site_triggers( ClockInterface $clock ): array {
		$triggers = array( new PostPublished( $clock ), new PostUpdated( $clock ), new UserRegistered( $clock ), new CommentApproved( $clock ) );
		if ( null === WooCommerceSupport::unavailable_reason() ) {
			array_push( $triggers, new OrderSubmitted( $clock ), new OrderStatusChanged( $clock ), new OrderPaid( $clock ), new OrderCompleted( $clock ), new OrderCancelled( $clock ) );
		}

		return $triggers;
	}

	/**
	 * A set of the given triggers, with the providers they need.
	 *
	 * @param array                 $triggers    Triggers.
	 * @param array<string, string> $unavailable Unavailable trigger IDs with the reason.
	 *
	 * @phpstan-param list<TriggerInterface> $triggers
	 */
	public static function of( array $triggers, array $unavailable = array() ): self {
		$by_id     = array();
		$providers = array( new EventProvider(), new SiteProvider(), new PostProvider(), new UserProvider(), new CommentProvider() );
		$orders    = false;
		foreach ( $triggers as $trigger ) {
			$by_id[ $trigger->definition()->id() ] = $trigger;
			$orders                                = $orders || in_array( 'order', $trigger->definition()->provider_ids(), true );
		}
		if ( $orders ) {
			$providers[] = new OrderProvider();
		}

		return new self( $by_id, $providers, $unavailable );
	}

	/**
	 * The triggers that select events by the flow's options, by trigger ID.
	 *
	 * @return array<string, EventFilterInterface>
	 */
	public function filters(): array {
		return array_filter( $this->triggers, static fn ( TriggerInterface $trigger ): bool => $trigger instanceof EventFilterInterface );
	}

	/**
	 * Synthetic sample labels by trigger ID, then sample ID.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function sample_labels(): array {
		$labels = array();
		foreach ( $this->triggers as $id => $trigger ) {
			$providers     = $trigger->definition()->provider_ids();
			$labels[ $id ] = match ( true ) {
				in_array( 'order', $providers, true )   => OrderSamples::labels(),
				in_array( 'comment', $providers, true ) => CommentSamples::labels(),
				in_array( 'user', $providers, true )    => UserSamples::labels(),
				default                                 => PostSamples::labels(),
			};
		}

		return $labels;
	}

	/**
	 * A synthetic sample's field values by provider ID; empty for an unknown sample.
	 *
	 * @param string $sample_id Sample ID.
	 * @return array<string, array<string, DataValue>>
	 */
	public static function sample_values( string $sample_id ): array {
		$post = PostSamples::fields( $sample_id );
		if ( null !== $post ) {
			return array( 'post' => $post );
		}

		$user = UserSamples::fields( $sample_id );
		if ( null !== $user ) {
			return array( 'user' => $user );
		}

		// A synthetic comment is on the synthetic post.
		$comment = CommentSamples::fields( $sample_id );
		if ( null !== $comment ) {
			return array(
				'comment' => $comment,
				'post'    => PostSamples::fields( PostSamples::BASIC ) ?? array(),
			);
		}

		$order = OrderSamples::fields( $sample_id );

		return null === $order ? array() : array( 'order' => $order );
	}
}
