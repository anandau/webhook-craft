<?php
/**
 * Engine catalog tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Engine\Catalog;

use LogicException;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Data\Scope;

/**
 * Covers the catalog's frozen-registry and kind checks, and scope guards.
 */
final class EngineCatalogTest extends TestCase {

	public function test_requires_frozen_registries(): void {
		$triggers     = new Registry( TriggerInterface::class );
		$providers    = new Registry( DataProviderInterface::class );
		$transformers = new Registry( TransformerInterface::class );
		$operators    = new Registry( ConditionOperatorInterface::class );
		$providers->freeze();
		$transformers->freeze();
		$operators->freeze();

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_not_frozen' ) );
		new EngineCatalog( $triggers, $providers, $transformers, $operators );
	}

	public function test_requires_registries_of_the_right_kind(): void {
		$triggers  = new Registry( TriggerInterface::class );
		$providers = new Registry( DataProviderInterface::class );
		$wrong     = new Registry( ConditionOperatorInterface::class );
		$operators = new Registry( ConditionOperatorInterface::class );
		foreach ( array( $triggers, $providers, $wrong, $operators ) as $registry ) {
			$registry->freeze();
		}

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_wrong_kind' ) );
		new EngineCatalog( $triggers, $providers, $wrong, $operators );
	}

	public function test_unavailable_triggers_are_listed_with_their_reason(): void {
		$registries = self::frozen();
		$catalog    = new EngineCatalog(
			$registries[0],
			$registries[1],
			$registries[2],
			$registries[3],
			array(
				'wc.order.paid'      => 'webhook_craft_woocommerce_missing',
				'wc.order.cancelled' => 'webhook_craft_woocommerce_missing',
			)
		);

		self::assertSame( 'webhook_craft_woocommerce_missing', $catalog->unavailable_reason( 'wc.order.paid' ) );
		self::assertNull( $catalog->unavailable_reason( 'wp.post.published' ) );
		self::assertNull( $catalog->trigger( 'wc.order.paid' ) );
		self::assertSame(
			array(
				array(
					'id'     => 'wc.order.cancelled',
					'reason' => 'webhook_craft_woocommerce_missing',
				),
				array(
					'id'     => 'wc.order.paid',
					'reason' => 'webhook_craft_woocommerce_missing',
				),
			),
			$catalog->unavailable_triggers()
		);
		self::assertSame( array(), ( new EngineCatalog( ...self::frozen() ) )->unavailable_triggers() );
	}

	/**
	 * Four empty frozen registries.
	 *
	 * @return array{Registry<TriggerInterface>, Registry<DataProviderInterface>, Registry<TransformerInterface>, Registry<ConditionOperatorInterface>}
	 */
	private static function frozen(): array {
		$registries = array( new Registry( TriggerInterface::class ), new Registry( DataProviderInterface::class ), new Registry( TransformerInterface::class ), new Registry( ConditionOperatorInterface::class ) );
		foreach ( $registries as $registry ) {
			$registry->freeze();
		}

		return $registries;
	}

	public function test_root_scope_has_no_element(): void {
		$scope = Scope::root();

		self::assertFalse( $scope->is_element() );
		self::assertFalse( $scope->has_item_schema() );
		self::assertNull( $scope->item_field( 'name' ) );

		$this->expectExceptionObject( new LogicException( 'webhook_craft_not_an_element_scope' ) );
		$scope->item();
	}

	public function test_element_scope_without_schema(): void {
		$scope = Scope::element( DataValue::string( 'x' ), 3, null, null, Sensitivity::STANDARD );

		self::assertTrue( $scope->is_element() );
		self::assertSame( 3, $scope->index() );
		self::assertFalse( $scope->has_item_schema() );
	}
}
