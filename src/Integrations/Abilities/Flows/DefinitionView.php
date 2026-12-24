<?php
/**
 * What an agent sees of a flow definition, and what it may write back.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;

/**
 * A flow definition as an agent may see it (ADR-0030; D85: A):
 *
 * - The `destination` is never shown: not its URL, headers, query, credential or
 *   authentication settings. Only whether one is configured, and its method, body format,
 *   timeout and authentication type, are summarized.
 * - Text typed into the rest of the definition is shown as typed, except text that holds a
 *   URL or an email address, which is replaced by `[withheld]` (OutputPolicy). Numbers, money
 *   strings, null, `{}` and `[]` keep their exact form.
 *
 * And what a draft tool may write: a definition without a `destination` and without any
 * `[withheld]` value, so an agent can neither set where a flow sends nor write a placeholder
 * over a value it was not shown. The destination of the existing draft, or else of the
 * active revision, is kept as it is.
 */
final class DefinitionView {

	/**
	 * The definition's destination key.
	 */
	public const DESTINATION = 'destination';

	/**
	 * The member a destination goes before.
	 */
	private const DELIVERY = 'delivery';

	/**
	 * The definition without its destination, with URL and email text withheld.
	 *
	 * @param DataValue $definition Definition (an object).
	 */
	public static function project( DataValue $definition ): string {
		if ( ValueType::OBJECT !== $definition->type() ) {
			return JsonSerializer::for_configuration()->serialize( self::withhold( $definition ) );
		}

		$entries = array();
		foreach ( $definition->object_entries() as list( $key, $value ) ) {
			if ( self::DESTINATION !== $key ) {
				$entries[] = array( $key, $value );
			}
		}

		return JsonSerializer::for_configuration()->serialize( self::withhold( DataValue::object_from_entries( $entries ) ) );
	}

	/**
	 * A summary of the destination that holds no URL, header, query or credential.
	 *
	 * @param DataValue $definition Definition (an object).
	 * @return array{configured: bool, method: string|null, body_format: string|null, timeout_seconds: int|null, authentication_type: string|null}
	 */
	public static function destination( DataValue $definition ): array {
		$destination = self::member( $definition, self::DESTINATION );
		$object      = null !== $destination && ValueType::OBJECT === $destination->type();
		$auth        = $object ? self::member( $destination, 'authentication' ) : null;

		return array(
			'configured'          => $object,
			'method'              => $object ? self::text( self::member( $destination, 'method' ) ) : null,
			'body_format'         => $object ? self::text( self::member( $destination, 'body_format' ) ) : null,
			'timeout_seconds'     => $object ? self::whole( self::member( $destination, 'timeout_seconds' ) ) : null,
			'authentication_type' => null !== $auth && ValueType::OBJECT === $auth->type() ? self::text( self::member( $auth, 'type' ) ) : null,
		);
	}

	/**
	 * Why a candidate from an agent cannot be written, or null when it can.
	 *
	 * @param DataValue $candidate Candidate definition.
	 */
	public static function refusal( DataValue $candidate ): ?string {
		if ( ValueType::OBJECT !== $candidate->type() ) {
			return 'webhook_craft_invalid_type';
		}

		if ( null !== self::member( $candidate, self::DESTINATION ) ) {
			return 'webhook_craft_agent_destination_forbidden';
		}

		return self::holds_withheld( $candidate ) ? 'webhook_craft_agent_withheld_value' : null;
	}

	/**
	 * A candidate with the destination of the current definition, if it has one. The
	 * destination goes where the flow schema puts it, before `delivery` (or last without one),
	 * so a draft saved by an agent keeps the order a person's editor writes.
	 *
	 * @param DataValue      $candidate Candidate definition, accepted by refusal().
	 * @param DataValue|null $current   The current draft, or else the active definition.
	 */
	public static function with_destination( DataValue $candidate, ?DataValue $current ): DataValue {
		$destination = null === $current || ValueType::OBJECT !== $current->type() ? null : self::member( $current, self::DESTINATION );
		if ( null === $destination ) {
			return $candidate;
		}

		$entries = array();
		$placed  = false;
		foreach ( $candidate->object_entries() as $entry ) {
			if ( ! $placed && self::DELIVERY === $entry[0] ) {
				$entries[] = array( self::DESTINATION, $destination );
				$placed    = true;
			}
			$entries[] = $entry;
		}
		if ( ! $placed ) {
			$entries[] = array( self::DESTINATION, $destination );
		}

		return DataValue::object_from_entries( $entries );
	}

	/**
	 * A value with every string, and every key, that holds a URL or an email address replaced.
	 *
	 * @param DataValue $value Value.
	 */
	private static function withhold( DataValue $value ): DataValue {
		$type = $value->type();
		if ( ValueType::STRING === $type ) {
			$text = $value->raw();

			return is_string( $text ) && OutputPolicy::exposes( $text ) ? DataValue::string( OutputPolicy::WITHHELD ) : $value;
		}

		if ( ValueType::LIST === $type ) {
			return DataValue::list_of( array_map( array( self::class, 'withhold' ), $value->list_items() ) );
		}

		if ( ValueType::OBJECT !== $type ) {
			return $value;
		}

		// Every key that stays is reserved first, so a placeholder never takes a later key's
		// name, such as a literal `[withheld]` or `[withheld] 2`.
		$used = array();
		foreach ( $value->object_entries() as list( $key ) ) {
			if ( ! OutputPolicy::exposes( $key ) ) {
				$used[ $key ] = true;
			}
		}

		$entries = array();
		foreach ( $value->object_entries() as list( $key, $member ) ) {
			if ( OutputPolicy::exposes( $key ) ) {
				$key          = self::free_key( $used );
				$used[ $key ] = true;
			}
			$entries[] = array( $key, self::withhold( $member ) );
		}

		return DataValue::object_from_entries( $entries );
	}

	/**
	 * A `[withheld]` key not used yet in this object.
	 *
	 * @param array<string, bool> $used Keys used.
	 */
	private static function free_key( array $used ): string {
		$key = OutputPolicy::WITHHELD;
		for ( $n = 2; isset( $used[ $key ] ); $n++ ) {
			$key = OutputPolicy::WITHHELD . ' ' . $n;
		}

		return $key;
	}

	/**
	 * Whether a value holds `[withheld]` as a string or a key.
	 *
	 * @param DataValue $value Value.
	 */
	private static function holds_withheld( DataValue $value ): bool {
		$type = $value->type();
		if ( ValueType::STRING === $type ) {
			$text = $value->raw();

			return is_string( $text ) && str_contains( $text, OutputPolicy::WITHHELD );
		}

		$members = array();
		if ( ValueType::LIST === $type ) {
			$members = $value->list_items();
		} elseif ( ValueType::OBJECT === $type ) {
			foreach ( $value->object_entries() as list( $key, $member ) ) {
				if ( str_contains( $key, OutputPolicy::WITHHELD ) ) {
					return true;
				}
				$members[] = $member;
			}
		}

		foreach ( $members as $member ) {
			if ( self::holds_withheld( $member ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An object member, or null when it is absent.
	 *
	 * @param DataValue $value Object.
	 * @param string    $key   Key.
	 */
	private static function member( DataValue $value, string $key ): ?DataValue {
		if ( ValueType::OBJECT !== $value->type() ) {
			return null;
		}

		foreach ( $value->object_entries() as list( $name, $value ) ) {
			if ( $name === $key ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * A string value, or null.
	 *
	 * @param DataValue|null $value Value.
	 */
	private static function text( ?DataValue $value ): ?string {
		$raw = null === $value ? null : $value->raw();

		return is_string( $raw ) && ValueType::STRING === $value?->type() && ! OutputPolicy::exposes( $raw ) ? $raw : null;
	}

	/**
	 * An integer value, or null.
	 *
	 * @param DataValue|null $value Value.
	 */
	private static function whole( ?DataValue $value ): ?int {
		$raw = null === $value ? null : $value->raw();

		return is_int( $raw ) ? $raw : null;
	}
}
