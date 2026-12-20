<?php
/**
 * The plugin without WooCommerce.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Flow\FlowPublishException;
use WPVibes\WebhookCraft\Bootstrap\BuiltinCatalog;
use WPVibes\WebhookCraft\Bootstrap\TriggerSet;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * 4B criterion 1 on the integration site, which has no WooCommerce: the order triggers are
 * unavailable with the reason, publishing an order flow is refused with a stable code, and
 * the WordPress trigger is unaffected.
 */
final class WooCommerceAbsentTest extends IntegrationTestCase {

	public function test_order_triggers_are_unavailable_with_the_reason(): void {
		self::assertNull( WooCommerceSupport::version() );
		self::assertSame( WooCommerceSupport::MISSING, WooCommerceSupport::unavailable_reason() );

		$set = TriggerSet::for_site( new FixedClock() );
		self::assertSame( array( 'wp.post.published' ), array_keys( $set->triggers ) );
		self::assertSame( array_fill_keys( WooCommerceSupport::TRIGGER_IDS, WooCommerceSupport::MISSING ), $set->unavailable );
		self::assertNotContains( 'order', array_map( static fn ( $provider ): string => $provider->definition()->id(), $set->providers ), 'The order provider is not loaded.' );

		$catalog = BuiltinCatalog::create( $set );
		self::assertSame( WooCommerceSupport::MISSING, $catalog->unavailable_reason( 'wc.order.paid' ) );
		self::assertCount( 5, $catalog->unavailable_triggers() );
		self::assertNotNull( $catalog->trigger( 'wp.post.published' ) );
	}

	public function test_publishing_an_order_flow_is_refused_with_a_stable_code(): void {
		$vault     = self::vault();
		$flows     = new FlowRepository( self::wpdb(), $vault, new FixedClock() );
		$lifecycle = new FlowLifecycle( $flows, new CredentialRepository( self::wpdb(), $vault, new FixedClock() ), BuiltinCatalog::create( TriggerSet::for_site( new FixedClock() ) ), $vault );
		$flow      = $flows->create( 'Order flow', 1 );

		self::assertContains( 'webhook_craft_trigger_unavailable@/trigger/id', self::rejection( static fn () => $lifecycle->publish( $flow->id, PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), 0, 1 ) ) );

		$lifecycle->publish( $flow->id, PilotCatalog::fixture( 'tests/Fixtures/flows/post-published.v1.json' ), 0, 1 );
		self::assertNotNull( $flows->find( $flow->id )?->active_revision_id, 'The WordPress trigger still publishes.' );
	}

	/**
	 * The error codes and pointers a publish is refused with.
	 *
	 * @param callable(): mixed $publish Publish call.
	 * @return list<string>
	 */
	private static function rejection( callable $publish ): array {
		try {
			$publish();
		} catch ( FlowPublishException $e ) {
			$codes = array();
			foreach ( $e->result->errors() as $error ) {
				$codes[] = $error->code . '@' . $error->pointer;
			}

			return $codes;
		}

		return array( 'accepted' );
	}
}
