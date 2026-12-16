<?php
/**
 * EventEnvelope tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Unit\Domain\Event;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Event\EntityReference;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;

/**
 * Covers envelope bounds and the no-platform-object rule.
 */
final class EventEnvelopeTest extends TestCase {

	private const EVENT_ID = '0b5c1f9e-8f6a-4c1e-9d2b-3a4f5e6d7c8b';

	/**
	 * UTC time.
	 */
	private function utc(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-16T06:00:00', new DateTimeZone( 'UTC' ) );
	}

	public function test_builds_status_change_envelope(): void {
		$event = new EventEnvelope(
			self::EVENT_ID,
			'wc.order.status_changed',
			$this->utc(),
			array( new EntityReference( 'order', 1042 ) ),
			array(
				'old_status' => DataValue::string( 'pending' ),
				'new_status' => DataValue::string( 'processing' ),
			)
		);

		self::assertSame( '2026-12-16T06:00:00Z', $event->occurred_at_rfc3339() );
		self::assertSame( 'processing', $event->context['new_status']->raw() );
		self::assertFalse( $event->is_sample );
	}

	public function test_rejects_non_utc_time(): void {
		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope( self::EVENT_ID, 'wp.post.published', new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Kolkata' ) ), array() );
	}

	public function test_rejects_invalid_event_id(): void {
		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope( 'not-a-uuid', 'wp.post.published', $this->utc(), array() );
	}

	public function test_rejects_container_context_values(): void {
		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope(
			self::EVENT_ID,
			'wp.post.published',
			$this->utc(),
			array(),
			array( 'dump' => DataValue::object_of( array() ) )
		);
	}

	public function test_rejects_missing_context_values(): void {
		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope( self::EVENT_ID, 'wp.post.published', $this->utc(), array(), array( 'old_status' => DataValue::missing() ) );
	}

	public function test_rejects_oversized_context(): void {
		$context = array();
		for ( $i = 0; $i <= EventEnvelope::MAX_CONTEXT_ENTRIES; $i++ ) {
			$context[ 'k' . $i ] = DataValue::integer( $i );
		}

		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope( self::EVENT_ID, 'wp.post.published', $this->utc(), array(), $context );
	}

	public function test_accepts_a_context_value_at_the_byte_limit(): void {
		$event = $this->with_context( array( 'note' => DataValue::string( str_repeat( 'a', EventEnvelope::MAX_CONTEXT_VALUE_BYTES ) ) ) );

		self::assertSame( EventEnvelope::MAX_CONTEXT_VALUE_BYTES, strlen( (string) $event->context['note']->raw() ) );
	}

	public function test_rejects_a_context_value_over_the_byte_limit(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_context_value_too_large' ) );
		$this->with_context( array( 'note' => DataValue::string( str_repeat( 'a', EventEnvelope::MAX_CONTEXT_VALUE_BYTES + 1 ) ) ) );
	}

	public function test_counts_multibyte_values_in_bytes_not_characters(): void {
		// "é" is two bytes in UTF-8: 129 characters are 258 bytes.
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_context_value_too_large' ) );
		$this->with_context( array( 'note' => DataValue::string( str_repeat( 'é', intdiv( EventEnvelope::MAX_CONTEXT_VALUE_BYTES, 2 ) + 1 ) ) ) );
	}

	public function test_applies_the_value_limit_to_decimals_and_datetimes_too(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_context_value_too_large' ) );
		$this->with_context( array( 'amount' => DataValue::decimal( '1.' . str_repeat( '0', EventEnvelope::MAX_CONTEXT_VALUE_BYTES ) ) ) );
	}

	public function test_accepts_context_at_the_aggregate_byte_limit(): void {
		$event = $this->with_context( $this->aggregate_context( 0 ) );

		self::assertCount( 8, $event->context );
	}

	public function test_rejects_context_over_the_aggregate_byte_limit(): void {
		$this->expectExceptionObject( new InvalidArgumentException( 'webhook_craft_context_bytes_exceeded' ) );
		$this->with_context( $this->aggregate_context( 1 ) );
	}

	public function test_small_scalars_stay_well_inside_the_limits(): void {
		$event = $this->with_context(
			array(
				'old_status' => DataValue::string( 'pending' ),
				'paid'       => DataValue::boolean( false ),
				'total'      => DataValue::decimal( '849.00' ),
				'customer'   => DataValue::integer( PHP_INT_MAX ),
				'paid_at'    => DataValue::null(),
				'changed_at' => DataValue::datetime( '2026-12-16T06:00:00Z' ),
			)
		);

		self::assertCount( 6, $event->context );
	}

	public function test_rejects_non_entity_objects(): void {
		$this->expectException( InvalidArgumentException::class );
		new EventEnvelope( self::EVENT_ID, 'wp.post.published', $this->utc(), array( new \stdClass() ) );
	}

	public function test_entity_reference_requires_positive_id(): void {
		$this->expectException( InvalidArgumentException::class );
		new EntityReference( 'order', 0 );
	}

	public function test_sample_reference_kinds(): void {
		self::assertTrue( SampleReference::fixture( 'synthetic.order.pilot_1042' )->is_synthetic() );
		self::assertFalse( SampleReference::record( new EntityReference( 'post', 123 ) )->is_synthetic() );

		$this->expectException( InvalidArgumentException::class );
		SampleReference::fixture( '../../etc/passwd' );
	}

	/**
	 * Builds an envelope with the given context.
	 *
	 * @param array<string, DataValue> $context Context.
	 */
	private function with_context( array $context ): EventEnvelope {
		return new EventEnvelope( self::EVENT_ID, 'wp.post.published', $this->utc(), array(), $context );
	}

	/**
	 * Eight entries whose keys and values total exactly MAX_CONTEXT_BYTES plus $extra bytes.
	 *
	 * @param int $extra Extra bytes added to the last value.
	 * @return array<string, DataValue>
	 */
	private function aggregate_context( int $extra ): array {
		$keys    = array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h' );
		$per_key = intdiv( EventEnvelope::MAX_CONTEXT_BYTES, count( $keys ) ) - 1;
		$context = array();

		foreach ( $keys as $index => $key ) {
			$length          = $per_key + ( 7 === $index ? $extra : 0 );
			$context[ $key ] = DataValue::string( str_repeat( 'x', $length ) );
		}

		return $context;
	}
}
