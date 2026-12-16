<?php
/**
 * Event envelope.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Event;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Registry\StableId;

/**
 * Normalized, bounded description of one occurrence of a trigger (ARCHITECTURE.md §5).
 *
 * Holds identifiers and a small typed context map (e.g. old/new status) only. It never
 * holds platform objects, closures, secrets or full record dumps. Sample events are
 * flagged and must never reach live dispatch.
 */
final class EventEnvelope {

	public const MAX_ENTITIES        = 8;
	public const MAX_CONTEXT_ENTRIES = 16;
	public const MAX_KEY_LENGTH      = 191;

	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/**
	 * Source entities.
	 *
	 * @var list<EntityReference>
	 */
	public readonly array $entities;

	/**
	 * Typed scalar context keyed by simple ID.
	 *
	 * @var array<string, DataValue>
	 */
	public readonly array $context;

	/**
	 * Constructor.
	 *
	 * @param string                   $event_id       Lowercase UUID.
	 * @param string                   $trigger_id     Stable trigger ID.
	 * @param DateTimeImmutable        $occurred_at    Occurrence time; must have a zero UTC offset.
	 * @param array                    $entities       Source entity references.
	 * @param array<string, DataValue> $context        Small typed scalar context.
	 * @param string|null              $dedupe_key     Adapter-provided occurrence identity, if any.
	 * @param string|null              $correlation_id Correlation ID (lowercase UUID), if any.
	 * @param bool                     $is_sample      Whether this is a preview sample.
	 * @throws InvalidArgumentException When invalid.
	 *
	 * @phpstan-param list<EntityReference> $entities
	 */
	public function __construct(
		public readonly string $event_id,
		public readonly string $trigger_id,
		public readonly DateTimeImmutable $occurred_at,
		array $entities,
		array $context = array(),
		public readonly ?string $dedupe_key = null,
		public readonly ?string $correlation_id = null,
		public readonly bool $is_sample = false
	) {
		if ( 1 !== preg_match( self::UUID_PATTERN, $event_id ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_event_id' );
		}

		if ( null !== $correlation_id && 1 !== preg_match( self::UUID_PATTERN, $correlation_id ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_correlation_id' );
		}

		if ( ! StableId::is_namespaced( $trigger_id ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_trigger_id' );
		}

		if ( 0 !== $occurred_at->getOffset() ) {
			throw new InvalidArgumentException( 'webhook_craft_event_time_not_utc' );
		}

		if ( null !== $dedupe_key && ( '' === $dedupe_key || strlen( $dedupe_key ) > self::MAX_KEY_LENGTH ) ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_dedupe_key' );
		}

		$this->entities = self::valid_entities( $entities );
		$this->context  = self::valid_context( $context );
	}

	/**
	 * Occurrence time as RFC3339 UTC.
	 */
	public function occurred_at_rfc3339(): string {
		return $this->occurred_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Validates entities.
	 *
	 * @param array<int|string, mixed> $entities Entities.
	 * @return list<EntityReference>
	 * @throws InvalidArgumentException When invalid.
	 */
	private static function valid_entities( array $entities ): array {
		if ( ! array_is_list( $entities ) || count( $entities ) > self::MAX_ENTITIES ) {
			throw new InvalidArgumentException( 'webhook_craft_invalid_entities' );
		}

		foreach ( $entities as $entity ) {
			if ( ! $entity instanceof EntityReference ) {
				throw new InvalidArgumentException( 'webhook_craft_invalid_entities' );
			}
		}

		/**
		 * Validated above.
		 *
		 * @var list<EntityReference> $entities
		 */
		return $entities;
	}

	/**
	 * Validates context: bounded, simple-ID keys, scalar or null non-missing values.
	 *
	 * @param array<int|string, mixed> $context Context.
	 * @return array<string, DataValue>
	 * @throws InvalidArgumentException When invalid.
	 */
	private static function valid_context( array $context ): array {
		if ( count( $context ) > self::MAX_CONTEXT_ENTRIES ) {
			throw new InvalidArgumentException( 'webhook_craft_context_too_large' );
		}

		foreach ( $context as $key => $value ) {
			if ( ! is_string( $key ) || ! StableId::is_simple( $key ) ) {
				throw new InvalidArgumentException( 'webhook_craft_invalid_context_key' );
			}

			if ( ! $value instanceof DataValue || $value->is_missing() || is_array( $value->raw() ) ) {
				throw new InvalidArgumentException( 'webhook_craft_invalid_context_value' );
			}
		}

		/**
		 * Validated above.
		 *
		 * @var array<string, DataValue> $context
		 */
		return $context;
	}
}
