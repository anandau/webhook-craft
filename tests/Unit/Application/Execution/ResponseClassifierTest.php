<?php
/**
 * Tests for the response classifier.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Application\Execution;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Application\Execution\ResponseClassifier;
use WPVibes\WebhookCraft\Application\Execution\TransportResult;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptOutcome;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;

/**
 * Outcome rules of ARCHITECTURE.md §10 and §11.3.
 *
 * @covers \WPVibes\WebhookCraft\Application\Execution\ResponseClassifier
 * @covers \WPVibes\WebhookCraft\Application\Execution\TransportResult
 */
final class ResponseClassifierTest extends TestCase {

	private const NOW = '2026-12-16T06:00:00Z';

	/**
	 * Now.
	 */
	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable( self::NOW, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A classifier with fixed jitter.
	 *
	 * @param int $jitter Jitter drawn.
	 */
	private static function classifier( int $jitter = 0 ): ResponseClassifier {
		return new ResponseClassifier( static fn ( int $max ): int => min( $jitter, $max ) );
	}

	/**
	 * State, attempt outcome, HTTP status and code of a classification.
	 *
	 * @param TransportResult $result      Result.
	 * @param string          $mode        Retry mode.
	 * @param bool            $idempotent  Receiver idempotency asserted.
	 * @param int             $attempt     Attempt number.
	 * @param int             $max         Attempt limit.
	 * @return array{string, string, int|null, string|null}
	 */
	private static function outcome( TransportResult $result, string $mode = 'safe_only', bool $idempotent = false, int $attempt = 1, int $max = 5 ): array {
		$outcome = self::classifier()->classify( $result, $mode, $idempotent, $attempt, $max, self::now() );

		return array( $outcome->status, $outcome->outcome, $outcome->http_status, $outcome->error_code );
	}

	public function test_2xx_is_delivered(): void {
		foreach ( array( 200, 201, 202, 204, 299 ) as $status ) {
			self::assertSame( array( DeliveryRecord::DELIVERED, AttemptOutcome::DELIVERED, $status, null ), self::outcome( TransportResult::response( $status, null, 12 ) ), (string) $status );
		}
	}

	public function test_redirects_and_client_errors_are_terminal_in_every_mode(): void {
		self::assertSame( array( DeliveryRecord::FAILED, AttemptOutcome::HTTP_ERROR, 302, 'webhook_craft_http_redirect_blocked' ), self::outcome( TransportResult::response( 302, null, 1 ), 'at_least_once', true ) );

		foreach ( array( 400, 401, 403, 404, 405, 409, 410, 413, 415, 422, 451 ) as $status ) {
			self::assertSame( array( DeliveryRecord::FAILED, AttemptOutcome::HTTP_ERROR, $status, 'webhook_craft_http_' . $status ), self::outcome( TransportResult::response( $status, '60', 1 ), 'at_least_once', true ), (string) $status );
		}
	}

	public function test_408_429_and_5xx_retry_only_when_the_mode_or_receiver_allows(): void {
		foreach ( array( 408, 429, 500, 502, 503, 504 ) as $status ) {
			$result = TransportResult::response( $status, null, 1 );

			self::assertSame( array( DeliveryRecord::FAILED, AttemptOutcome::HTTP_ERROR, $status, 'webhook_craft_http_' . $status ), self::outcome( $result ), 'safe_only without idempotency: ' . $status );
			self::assertSame( DeliveryRecord::RETRY_WAIT, self::outcome( $result, 'safe_only', true )[0], 'safe_only with idempotency: ' . $status );
			self::assertSame( DeliveryRecord::RETRY_WAIT, self::outcome( $result, 'at_least_once' )[0], 'at_least_once: ' . $status );
			self::assertSame( DeliveryRecord::FAILED, self::outcome( $result, 'at_least_once', false, 5, 5 )[0], 'out of attempts: ' . $status );
		}
	}

	public function test_a_request_proven_not_sent_is_retried_in_every_mode(): void {
		$result = TransportResult::not_sent( 'webhook_craft_dns_failed', 3 );

		self::assertSame( array( DeliveryRecord::RETRY_WAIT, AttemptOutcome::NOT_SENT, null, 'webhook_craft_dns_failed' ), self::outcome( $result ) );
		self::assertSame( array( DeliveryRecord::FAILED, AttemptOutcome::NOT_SENT, null, 'webhook_craft_dns_failed' ), self::outcome( $result, 'safe_only', false, 3, 3 ) );
	}

	public function test_a_destination_refused_at_send_time_is_blocked_in_every_mode(): void {
		$result = TransportResult::blocked( 'webhook_craft_destination_not_public', 2 );

		self::assertSame( array( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_destination_not_public' ), self::outcome( $result ) );
		self::assertSame( array( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, 'webhook_craft_destination_not_public' ), self::outcome( $result, 'at_least_once', true ), 'Never retried.' );
	}

	public function test_an_unknown_outcome_is_never_resent_in_safe_only(): void {
		$result = TransportResult::unknown( 'webhook_craft_timeout', 15000 );

		self::assertSame( array( DeliveryRecord::UNKNOWN, AttemptOutcome::UNKNOWN, null, 'webhook_craft_timeout' ), self::outcome( $result ) );
		self::assertSame( DeliveryRecord::RETRY_WAIT, self::outcome( $result, 'safe_only', true )[0], 'Unless the receiver asserted idempotency.' );
		self::assertSame( DeliveryRecord::RETRY_WAIT, self::outcome( $result, 'at_least_once' )[0] );
		self::assertSame( DeliveryRecord::UNKNOWN, self::outcome( $result, 'at_least_once', false, 5, 5 )[0], 'Out of attempts, the last outcome stays unknown.' );
		self::assertSame( array( DeliveryRecord::UNKNOWN, AttemptOutcome::UNKNOWN, null, 'webhook_craft_response_malformed' ), self::outcome( TransportResult::response( 101, null, 1 ) ), 'A final 1xx response is malformed.' );
	}

	public function test_backoff_grows_with_bounded_jitter(): void {
		$result = TransportResult::not_sent( 'webhook_craft_connect_failed', 1 );
		$due    = static fn ( int $attempt, int $jitter ): ?string => self::classifier( $jitter )->classify( $result, 'safe_only', false, $attempt, 8, self::now() )->next_attempt_at;

		self::assertSame( '2026-12-16 06:01:00', $due( 1, 0 ) );
		self::assertSame( '2026-12-16 06:05:00', $due( 2, 0 ) );
		self::assertSame( '2026-12-16 06:15:00', $due( 3, 0 ) );
		self::assertSame( '2026-12-16 07:00:00', $due( 4, 0 ) );
		self::assertSame( '2026-12-16 07:00:00', $due( 7, 0 ) );
		self::assertSame( '2026-12-16 06:01:06', $due( 1, 6 ), 'Jitter adds up to 10%.' );
		self::assertSame( '2026-12-16 06:01:06', $due( 1, 999 ), 'Jitter is bounded even if the source misbehaves.' );
		self::assertSame( '2026-12-16 07:06:00', $due( 4, 360 ) );
	}

	public function test_retry_after_replaces_the_backoff_within_bounds(): void {
		$retry = static fn ( ?string $header ): ?string => self::classifier()->classify( TransportResult::response( 503, $header, 1 ), 'at_least_once', false, 1, 5, self::now() )->next_attempt_at;

		self::assertSame( '2026-12-16 06:02:00', $retry( '120' ) );
		self::assertSame( '2026-12-16 06:00:01', $retry( '0' ), 'At least one second.' );
		self::assertSame( '2026-12-17 06:00:00', $retry( '999999' ), 'At most a day.' );
		self::assertSame( '2026-12-16 06:30:00', $retry( 'Wed, 16 Dec 2026 06:30:00 GMT' ) );
		self::assertSame( '2026-12-16 06:00:01', $retry( 'Wed, 16 Dec 2026 05:00:00 GMT' ), 'A past date waits a second.' );
		self::assertSame( '2026-12-16 06:01:00', $retry( 'soon' ), 'An invalid value falls back to the backoff.' );
		self::assertSame( '2026-12-16 06:01:00', $retry( '-5' ) );
		self::assertSame( '2026-12-16 06:01:00', $retry( 'Thu, 16 Dec 2026 06:30:00 GMT' ), 'A date with the wrong weekday is invalid.' );
		self::assertSame( '2026-12-16 06:01:00', $retry( null ) );

		self::assertNull( ResponseClassifier::retry_after( '1.5', self::now() ) );
		self::assertSame( 30, ResponseClassifier::retry_after( ' 30 ', self::now() ) );
	}

	public function test_transport_results_reject_impossible_statuses(): void {
		$this->expectException( \InvalidArgumentException::class );
		TransportResult::response( 600, null, 1 );
	}
}
