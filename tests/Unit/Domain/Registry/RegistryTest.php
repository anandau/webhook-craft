<?php
/**
 * Registry tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Registry;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Domain\Registry\Registry;
use WPVibes\WebhookCraft\Domain\Registry\RegistryException;

/**
 * Covers registration lifecycle, duplicate rejection, kind checks and deterministic catalog.
 */
final class RegistryTest extends TestCase {

	/**
	 * The registered IDs, in the registry's order.
	 *
	 * @param Registry $registry Registry.
	 * @phpstan-param Registry<TransformerInterface> $registry
	 * @return list<string>
	 */
	private static function ids( Registry $registry ): array {
		return array_map( static fn ( TransformerInterface $entry ): string => $entry->definition()->id(), $registry->all() );
	}

	/**
	 * Transformer registry.
	 *
	 * @return Registry<TransformerInterface>
	 */
	private function transformers(): Registry {
		return new Registry( TransformerInterface::class );
	}

	public function test_registers_and_returns_entries_sorted_by_id(): void {
		$registry = $this->transformers();
		$registry->register( new FakeTransformer( 'text.upper' ) );
		$registry->register( new FakeTransformer( 'text.lower' ) );

		self::assertTrue( $registry->has( 'text.upper' ) );
		self::assertSame( 'text.lower', $registry->get( 'text.lower' )->definition()->id() );
		self::assertSame(
			array( 'text.lower', 'text.upper' ),
			array_map( static fn ( array $definition ): mixed => $definition['id'], $registry->catalog() )
		);
	}

	public function test_rejects_duplicate_ids(): void {
		$registry = $this->transformers();
		$registry->register( new FakeTransformer( 'text.trim' ) );

		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_duplicate_id' ) );
		$registry->register( new FakeTransformer( 'text.trim' ) );
	}

	public function test_rejects_wrong_kind(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_wrong_kind' ) );
		$this->transformers()->register( new FakeOperator() );
	}

	public function test_rejects_registration_after_freeze(): void {
		$registry = $this->transformers();
		$registry->freeze();

		self::assertTrue( $registry->is_frozen() );
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_frozen' ) );
		$registry->register( new FakeTransformer( 'text.trim' ) );
	}

	public function test_an_entry_that_registers_its_own_id_from_inside_its_registration_is_a_duplicate(): void {
		$registry = $this->transformers();
		$self     = null;
		$self     = new ReentrantTransformer(
			'text.trim',
			static function () use ( &$self, $registry ): void {
				self::assertInstanceOf( ReentrantTransformer::class, $self );
				$registry->register( $self );
			}
		);

		try {
			$registry->register( $self );
			self::fail( 'The outer registration of the same ID must be refused.' );
		} catch ( RegistryException $error ) {
			self::assertEquals( RegistryException::because( 'webhook_craft_registry_duplicate_id' ), $error );
		}
		self::assertSame( array( 'text.trim' ), self::ids( $registry ), 'Registered once.' );
	}

	public function test_an_entry_may_register_another_from_inside_its_registration(): void {
		$registry = $this->transformers();
		$registry->register(
			new ReentrantTransformer(
				'text.upper',
				static function () use ( $registry ): void {
					$registry->register( new FakeTransformer( 'text.lower' ) );
				}
			)
		);

		self::assertSame( array( 'text.lower', 'text.upper' ), self::ids( $registry ), 'Both, in ID order.' );
	}

	public function test_an_entry_that_freezes_the_registry_from_inside_its_registration_is_not_added(): void {
		$registry = $this->transformers();

		try {
			$registry->register(
				new ReentrantTransformer(
					'text.trim',
					static function () use ( $registry ): void {
						$registry->freeze();
					}
				)
			);
			self::fail( 'Nothing is added once the registry is frozen.' );
		} catch ( RegistryException $error ) {
			self::assertEquals( RegistryException::because( 'webhook_craft_registry_frozen' ), $error );
		}
		self::assertSame( array(), $registry->all() );
	}

	public function test_unknown_id_throws(): void {
		$this->expectExceptionObject( RegistryException::because( 'webhook_craft_registry_unknown_id' ) );
		$this->transformers()->get( 'text.missing' );
	}

	public function test_catalog_entries_are_json_serializable_with_stable_shape(): void {
		$registry = $this->transformers();
		$registry->register( new FakeTransformer( 'text.trim' ) );

		$json = json_encode( $registry->catalog(), JSON_THROW_ON_ERROR );
		self::assertStringContainsString( '"accepted_types":["string"]', $json );
		self::assertStringContainsString( '"accepts_missing":false', $json );
		self::assertStringContainsString( '"returns_missing":false', $json );
	}
}
