<?php
/**
 * Master key readiness tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Infrastructure;

use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyReadiness;

/**
 * Covers key classification. Keys here are generated per test run; none is a real secret.
 */
final class MasterKeyReadinessTest extends TestCase {

	public function test_missing(): void {
		self::assertSame( MasterKeyReadiness::MISSING, MasterKeyReadiness::evaluate( null ) );
		self::assertSame( MasterKeyReadiness::MISSING, MasterKeyReadiness::evaluate( '  ' ) );
	}

	public function test_ready_for32_random_bytes(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test key generation.
		$key = base64_encode( random_bytes( 32 ) );

		self::assertSame( MasterKeyReadiness::READY, MasterKeyReadiness::evaluate( $key ) );
	}

	public function test_malformed_for_wrong_length_or_encoding(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test key generation.
		$short = base64_encode( random_bytes( 16 ) );

		self::assertSame( MasterKeyReadiness::MALFORMED, MasterKeyReadiness::evaluate( $short ) );
		self::assertSame( MasterKeyReadiness::MALFORMED, MasterKeyReadiness::evaluate( 'not base64 at all!' ) );
	}
}
