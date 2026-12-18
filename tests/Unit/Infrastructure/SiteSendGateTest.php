<?php
/**
 * Tests for the site send gate.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate;

/**
 * Sending is off unless every condition holds, and the first that fails is the reason
 * (decisions D23, D26, D27; ADR-0018).
 *
 * @covers \WPVibes\WebhookCraft\Infrastructure\System\SiteSendGate
 */
final class SiteSendGateTest extends TestCase {

	/**
	 * A gate with every condition met, except the overrides.
	 *
	 * @param array<string, mixed> $overrides Constructor arguments by name.
	 */
	private static function gate( array $overrides = array() ): SiteSendGate {
		$values = array_merge(
			array(
				'environment'     => 'production',
				'enabled'         => true,
				'recorded_origin' => 'shop.example.com',
				'current_origin'  => 'shop.example.com',
				'resume_required' => false,
				'curl'            => true,
				'proxy'           => false,
				'paused'          => false,
			),
			$overrides
		);

		return new SiteSendGate( ...$values );
	}

	public function test_a_production_site_that_opted_in_may_send(): void {
		self::assertNull( self::gate()->reason() );
		self::assertTrue( self::gate()->allows() );
	}

	public function test_each_condition_holds_deliveries_with_its_reason(): void {
		$cases = array(
			'webhook_craft_not_production'    => array( 'environment' => 'staging' ),
			'webhook_craft_outbound_disabled' => array( 'enabled' => false ),
			'webhook_craft_origin_unrecorded' => array( 'recorded_origin' => null ),
			'webhook_craft_origin_mismatch'   => array( 'current_origin' => 'staging.example.com' ),
			'webhook_craft_resume_required'   => array( 'resume_required' => true ),
			'webhook_craft_curl_unavailable'  => array( 'curl' => false ),
			'webhook_craft_proxy_configured'  => array( 'proxy' => true ),
			'webhook_craft_paused'            => array( 'paused' => true ),
		);

		foreach ( $cases as $reason => $overrides ) {
			self::assertSame( $reason, self::gate( $overrides )->reason(), $reason );
			self::assertFalse( self::gate( $overrides )->allows(), $reason );
		}
	}

	public function test_the_environment_and_opt_in_are_reported_first(): void {
		foreach ( array( 'local', 'development', 'staging', '' ) as $environment ) {
			self::assertSame(
				'webhook_craft_not_production',
				self::gate(
					array(
						'environment' => $environment,
						'enabled'     => false,
						'curl'        => false,
					)
				)->reason(),
				$environment
			);
		}

		self::assertSame(
			'webhook_craft_outbound_disabled',
			self::gate(
				array(
					'enabled'        => false,
					'current_origin' => 'clone.example.com',
				)
			)->reason()
		);
	}

	public function test_a_pause_is_reported_before_anything_else(): void {
		self::assertSame(
			'webhook_craft_paused',
			self::gate(
				array(
					'paused'      => true,
					'environment' => 'staging',
					'enabled'     => false,
				)
			)->reason()
		);
	}
}
