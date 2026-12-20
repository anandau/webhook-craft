<?php
/**
 * Capture overhead measurement (ADR-0003, ARCHITECTURE.md §17.4).
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;
use WPVibes\WebhookCraft\Integrations\WooCommerce\Triggers\OrderStatusChanged;
use WPVibes\WebhookCraft\Integrations\WooCommerce\WooCommerceSupport;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;

/**
 * 4B criterion 7: the synchronous work of capturing an order event, measured with synthetic
 * orders. The span is the dispatcher's `emit`: provider reads, compilation and outbox writes,
 * with HTTP refused. Each event is a status change of the same order, so every run writes its
 * deliveries (a repeated submission would only hit the dedupe).
 *
 * The 100 ms p95 for one flow and 10 lines is an engineering target, not a guarantee, so this
 * test asserts only that every run queued its deliveries. The results are written as JSON to
 * the file `WEBHOOK_CRAFT_BENCHMARK_OUT` names, for CI to print and keep; `docs/` records them.
 */
final class CaptureOverheadTest extends WooCommerceTestCase {

	private const WARM_UP = 3;

	public function test_capture_overhead(): void {
		$results = array(
			'php'         => PHP_VERSION,
			'wordpress'   => get_bloginfo( 'version' ),
			'woocommerce' => WooCommerceSupport::version(),
			'hpos'        => OrderUtil::custom_orders_table_usage_is_enabled(),
			'database'    => self::wpdb()->db_server_info(),
			'machine'     => php_uname( 'm' ),
			'profiles'    => array(
				self::profile( $this->measure( 1, 10, 60 ), 1, 10 ),
				self::profile( $this->measure( 10, 100, 20 ), 10, 100 ),
			),
		);

		$out = getenv( 'WEBHOOK_CRAFT_BENCHMARK_OUT' );
		if ( is_string( $out ) && '' !== $out ) {
			self::assertNotFalse( file_put_contents( $out, (string) wp_json_encode( $results, JSON_PRETTY_PRINT ) ) );
		}
	}

	/**
	 * Times `$runs` captures of an order with `$lines` lines for `$flows` enabled flows.
	 *
	 * @param int $flows Enabled flows.
	 * @param int $lines Order lines.
	 * @param int $runs  Measured runs, after the warm-up.
	 * @return list<float> Milliseconds per measured run.
	 */
	private function measure( int $flows, int $lines, int $runs ): array {
		$this->setUp_tables();
		$order = self::order_with_lines( $lines );

		$trigger = new OrderStatusChanged( new FixedClock() );
		for ( $i = 0; $i < $flows; $i++ ) {
			$this->enabled( self::pilot_flow( OrderStatusChanged::ID ), 'Benchmark ' . $i );
		}
		$dispatcher = $this->dispatcher();

		$times = array();
		for ( $run = 0; $run < self::WARM_UP + $runs; $run++ ) {
			$event = $trigger->event( $order, 0 === $run % 2 ? 'processing' : 'on-hold', 0 === $run % 2 ? 'on-hold' : 'processing' );
			self::assertNotNull( $event );

			$start = hrtime( true );
			$dispatcher->emit( $event );
			$elapsed = ( hrtime( true ) - $start ) / 1e6;

			if ( $run >= self::WARM_UP ) {
				$times[] = $elapsed;
			}
		}

		self::assertCount( $flows * ( self::WARM_UP + $runs ), $this->all(), 'Every capture queued a delivery for every flow.' );

		return $times;
	}

	/**
	 * Empties the plugin's tables between profiles.
	 */
	private function setUp_tables(): void {
		parent::setUp();
	}

	/**
	 * A synthetic order with distinct lines.
	 *
	 * @param int $lines Lines.
	 */
	private static function order_with_lines( int $lines ): WC_Order {
		$order = new WC_Order();
		for ( $i = 1; $i <= $lines; $i++ ) {
			$order->add_product( self::product( 'Synthetic item ' . $i, (string) ( 10 + $i ) . '.50' ), 1 + $i % 3 );
		}
		$order->set_currency( 'INR' );
		$order->set_billing_first_name( 'ramesh' );
		$order->set_billing_last_name( 'sharma' );
		$order->set_billing_phone( '9876543210' );
		$order->set_billing_email( 'customer@example.com' );
		$order->set_billing_country( 'IN' );
		$order->set_payment_method( 'cod' );
		$order->calculate_totals( false );
		$order->set_status( 'processing' );
		$order->save();

		return $order;
	}

	/**
	 * Summary of one profile.
	 *
	 * @param array $times Milliseconds.
	 * @param int   $flows Flows.
	 * @param int   $lines Lines.
	 * @return array<string, int|float>
	 *
	 * @phpstan-param list<float> $times
	 */
	private static function profile( array $times, int $flows, int $lines ): array {
		sort( $times );
		$count = count( $times );

		return array(
			'flows'     => $flows,
			'lines'     => $lines,
			'runs'      => $count,
			'median_ms' => round( $times[ intdiv( $count, 2 ) ], 2 ),
			'p95_ms'    => round( $times[ (int) ceil( 0.95 * $count ) - 1 ], 2 ),
			'max_ms'    => round( $times[ $count - 1 ], 2 ),
		);
	}
}
