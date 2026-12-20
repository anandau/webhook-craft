<?php
/**
 * Synthetic order sample tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Integrations;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Samples\OrderSamples;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * The shipped synthetic order equals the pilot fixture, so a preview with it gives the
 * ARCHITECTURE.md §16 A payload (ADR-0025).
 */
final class OrderSamplesTest extends TestCase {

	public function test_the_pilot_sample_equals_the_fixture(): void {
		$fixture = json_decode( PilotCatalog::fixture( 'tests/Fixtures/samples/order-1042.synthetic.json' ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $fixture );
		self::assertSame( $fixture['sample_id'], OrderSamples::PILOT );

		$expected = $fixture['fields'];
		unset( $expected['event.type'] );

		$fields = OrderSamples::fields( OrderSamples::PILOT );
		self::assertNotNull( $fields );
		self::assertSame( $expected, json_decode( JsonSerializer::for_payloads()->serialize( DataValue::object_of( $fields ) ), true, 512, JSON_THROW_ON_ERROR ) );
		self::assertSame( 'decimal', $fields['order.total']->type()->value, 'Money is decimal text.' );
		self::assertFalse( isset( $fields['order.shipping.phone'] ), 'Absent shipping stays missing.' );
		self::assertNull( OrderSamples::fields( 'synthetic.order.other' ) );
	}
}
