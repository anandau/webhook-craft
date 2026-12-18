<?php
/**
 * Unit tests for the preview fixture provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Application\Preview;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Application\Preview\FixtureProvider;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;
use WPVibes\WebhookCraft\Tests\Support\SyntheticProvider;

/**
 * A fixture provider keeps the real provider's definition and answers only sample events, from
 * the fixture (ADR-0019).
 */
final class FixtureProviderTest extends TestCase {

	/**
	 * A provider of one post field.
	 */
	private static function real(): SyntheticProvider {
		return new SyntheticProvider(
			new ProviderDefinition( 'post', 'Post', array( new FieldDefinition( 'post.title', 'Title', ValueType::STRING, false, Sensitivity::STANDARD ) ) ),
			array( 'post.title' => DataValue::string( 'Real title' ) )
		);
	}

	/**
	 * An event.
	 *
	 * @param bool $sample Whether it is a preview sample.
	 */
	private static function event( bool $sample ): EventEnvelope {
		return new EventEnvelope(
			'0b7f9a52-3c1e-4d6a-9f0e-2a4b6c8d0e1f',
			'wp.post.published',
			new DateTimeImmutable( '2026-03-20T09:30:00', new DateTimeZone( 'UTC' ) ),
			array( new EntityReference( 'post', 1042 ) ),
			array(),
			null,
			null,
			$sample
		);
	}

	public function test_it_keeps_the_definition_and_answers_samples_from_the_fixture(): void {
		$real    = self::real();
		$fixture = new FixtureProvider( $real, array( 'post.title' => DataValue::string( 'Sample title' ) ) );
		$sample  = self::event( true );

		self::assertSame( $real->definition(), $fixture->definition() );
		self::assertTrue( $fixture->supports( $sample ) );
		self::assertEquals( DataValue::string( 'Sample title' ), $fixture->resolve( 'post.title', new ResolutionContext( $sample ) ) );
		self::assertTrue( $fixture->resolve( 'post.excerpt', new ResolutionContext( $sample ) )->is_missing(), 'A field the fixture lacks is missing, not read from the site.' );
		self::assertSame( array(), $real->calls, 'The real provider is never asked.' );
	}

	public function test_it_never_answers_a_real_event(): void {
		$fixture = new FixtureProvider( self::real(), array( 'post.title' => DataValue::string( 'Sample title' ) ) );
		$event   = self::event( false );

		self::assertFalse( $fixture->supports( $event ) );
		self::assertTrue( $fixture->resolve( 'post.title', new ResolutionContext( $event ) )->is_missing() );
	}
}
