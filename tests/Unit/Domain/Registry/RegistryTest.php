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
