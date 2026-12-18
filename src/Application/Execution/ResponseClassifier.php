<?php
/**
 * Response classifier.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AttemptOutcome;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;

/**
 * Turns a transport result into the delivery's next state (ARCHITECTURE.md §10, §11.3;
 * ADR-0004, ADR-0017).
 *
 * - 2xx is `delivered`: the receiver accepted the request, which says nothing about its
 *   business outcome.
 * - 3xx is `failed`: redirects are never followed. 408, 429 and 5xx may be retried; every
 *   other status is `failed`.
 * - A request proven not sent may always be retried. One refused by a send-time destination
 *   check (a name resolving to a non-public address) is `blocked`.
 * - An unknown outcome is `unknown`, never resent, unless the flow opted into
 *   `at_least_once` or the receiver asserted idempotency.
 * - `safe_only`, the default, retries 408, 429 and 5xx only when the receiver asserted
 *   idempotency: the receiver may already have acted on the request.
 * - Out of attempts, a retryable result becomes `failed`, or `unknown` when the last outcome
 *   was unknown.
 * - Retries wait 60 s, 300 s, 900 s, then 3600 s, plus up to 10% jitter; a valid
 *   `Retry-After` (seconds or an HTTP date) replaces that, bounded to 1 s–24 h.
 */
final class ResponseClassifier {

	public const AT_LEAST_ONCE = 'at_least_once';

	/**
	 * Base retry delays by attempt number, in seconds; the last repeats.
	 */
	private const BACKOFF = array( 60, 300, 900, 3600 );

	/**
	 * Longest wait honoured from `Retry-After`.
	 */
	private const MAX_RETRY_AFTER = 86400;

	/**
	 * Draws jitter: an integer from 0 to the given maximum.
	 *
	 * @var Closure(int): int
	 */
	private Closure $jitter;

	/**
	 * Constructor.
	 *
	 * @param Closure|null $jitter Jitter source; `random_int( 0, $max )` when null.
	 * @phpstan-param (Closure(int): int)|null $jitter
	 */
	public function __construct( ?Closure $jitter = null ) {
		$this->jitter = $jitter ?? static fn ( int $max ): int => random_int( 0, $max );
	}

	/**
	 * The outcome of an attempt.
	 *
	 * @param TransportResult   $result              What the transport learned.
	 * @param string            $retry_mode          `safe_only` or `at_least_once`.
	 * @param bool              $receiver_idempotent Whether the flow asserted receiver idempotency.
	 * @param int               $attempt_no          This attempt's number, from 1.
	 * @param int               $max_attempts        Attempt limit.
	 * @param DateTimeImmutable $now                 Now.
	 */
	public function classify( TransportResult $result, string $retry_mode, bool $receiver_idempotent, int $attempt_no, int $max_attempts, DateTimeImmutable $now ): AttemptOutcome {
		$tolerant = self::AT_LEAST_ONCE === $retry_mode || $receiver_idempotent;
		$more     = $attempt_no < $max_attempts;

		if ( TransportResult::BLOCKED === $result->kind ) {
			return new AttemptOutcome( DeliveryRecord::BLOCKED, AttemptOutcome::BLOCKED, null, $result->error_code ?? 'webhook_craft_destination_blocked', null, $result->duration_ms );
		}

		if ( TransportResult::NOT_SENT === $result->kind ) {
			return $more
				? $this->retry( AttemptOutcome::NOT_SENT, null, $result->error_code, null, $attempt_no, $now, $result->duration_ms )
				: new AttemptOutcome( DeliveryRecord::FAILED, AttemptOutcome::NOT_SENT, null, $result->error_code, null, $result->duration_ms );
		}

		$status = $result->status;
		if ( TransportResult::RESPONSE !== $result->kind || null === $status || $status < 200 ) {
			$code = $result->error_code ?? 'webhook_craft_response_malformed';

			return $tolerant && $more
				? $this->retry( AttemptOutcome::UNKNOWN, null, $code, null, $attempt_no, $now, $result->duration_ms )
				: new AttemptOutcome( DeliveryRecord::UNKNOWN, AttemptOutcome::UNKNOWN, null, $code, null, $result->duration_ms );
		}

		if ( $status < 300 ) {
			return new AttemptOutcome( DeliveryRecord::DELIVERED, AttemptOutcome::DELIVERED, $status, null, null, $result->duration_ms );
		}

		$code = $status < 400 ? 'webhook_craft_http_redirect_blocked' : 'webhook_craft_http_' . $status;
		if ( ( 408 === $status || 429 === $status || $status >= 500 ) && $tolerant && $more ) {
			return $this->retry( AttemptOutcome::HTTP_ERROR, $status, $code, $result->retry_after, $attempt_no, $now, $result->duration_ms );
		}

		return new AttemptOutcome( DeliveryRecord::FAILED, AttemptOutcome::HTTP_ERROR, $status, $code, null, $result->duration_ms );
	}

	/**
	 * A retry, due after the backoff or a valid `Retry-After`.
	 *
	 * @param string            $outcome     Attempt outcome.
	 * @param int|null          $status      HTTP status.
	 * @param string|null       $code        Error code.
	 * @param string|null       $retry_after `Retry-After` header.
	 * @param int               $attempt_no  Attempt number.
	 * @param DateTimeImmutable $now         Now.
	 * @param int               $duration_ms Time spent.
	 */
	private function retry( string $outcome, ?int $status, ?string $code, ?string $retry_after, int $attempt_no, DateTimeImmutable $now, int $duration_ms ): AttemptOutcome {
		$delay = null === $retry_after ? null : self::retry_after( $retry_after, $now );
		if ( null === $delay ) {
			$base  = self::BACKOFF[ min( max( $attempt_no, 1 ), count( self::BACKOFF ) ) - 1 ];
			$delay = $base + max( 0, min( intdiv( $base, 10 ), ( $this->jitter )( intdiv( $base, 10 ) ) ) );
		}

		$due = $now->setTimezone( new DateTimeZone( 'UTC' ) )->modify( sprintf( '+%d seconds', $delay ) )->format( 'Y-m-d H:i:s' );

		return new AttemptOutcome( DeliveryRecord::RETRY_WAIT, $outcome, $status, $code, $due, $duration_ms );
	}

	/**
	 * The wait a `Retry-After` value asks for, bounded to 1 s–24 h, or null when invalid.
	 *
	 * @param string            $value Header value: delay seconds or an HTTP date.
	 * @param DateTimeImmutable $now   Now.
	 */
	public static function retry_after( string $value, DateTimeImmutable $now ): ?int {
		$value = trim( $value );
		if ( 1 === preg_match( '/^[0-9]{1,10}\z/', $value ) ) {
			return max( 1, min( self::MAX_RETRY_AFTER, (int) $value ) );
		}

		$date = DateTimeImmutable::createFromFormat( '!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'D, d M Y H:i:s \G\M\T' ) !== $value ) {
			return null;
		}

		return max( 1, min( self::MAX_RETRY_AFTER, $date->getTimestamp() - $now->getTimestamp() ) );
	}
}
