<?php
/**
 * What the assistant keeps of a model's candidate.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Integrations\Abilities\Flows\DefinitionView;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;

/**
 * Removes from a candidate what a model may never set (ADR-0032 §4), each with a warning:
 *
 * - A `destination`: where a flow sends, its headers, query and credentials always stay
 *   manual. The current destination is kept by the caller.
 * - Text or a key holding a URL or an email address: the text becomes empty, the member is
 *   dropped. A person types these.
 * - `[withheld]`: the model was shown the current definition with URL and email text
 *   withheld (D85). Where the candidate keeps exactly `[withheld]` at a location whose current
 *   text was withheld, the current text is put back; anywhere else the text becomes empty.
 */
final class CandidateCleaner {

	public const DESTINATION_IGNORED = 'webhook_craft_ai_destination_ignored';
	public const ADDRESS_REMOVED     = 'webhook_craft_ai_address_removed';
	public const WITHHELD_REMOVED    = 'webhook_craft_ai_withheld_removed';

	/**
	 * Warnings so far.
	 *
	 * @var list<array{code: string, pointer: string}>
	 */
	private array $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param DataValue|null $current The current definition, unprojected, or null for a new flow.
	 */
	private function __construct( private readonly ?DataValue $current ) {
	}

	/**
	 * A cleaned definition candidate.
	 *
	 * @param DataValue      $candidate Candidate (an object).
	 * @param DataValue|null $current   Current definition, or null.
	 * @return array{0: DataValue, 1: list<array{code: string, pointer: string}>}
	 */
	public static function definition( DataValue $candidate, ?DataValue $current ): array {
		$cleaner = new self( $current );
		$entries = array();
		foreach ( $candidate->object_entries() as list( $key, $member ) ) {
			if ( DefinitionView::DESTINATION === $key ) {
				$cleaner->warn( self::DESTINATION_IGNORED, array( $key ) );
				continue;
			}
			$entries[] = array( $key, $member );
		}

		$clean = $cleaner->walk( DataValue::object_from_entries( $entries ), array() );

		return array( $clean, $cleaner->warnings );
	}

	/**
	 * A cleaned value placed at a location of the current definition, such as a field's
	 * transform list.
	 *
	 * @param DataValue      $value    Value.
	 * @param string[]       $segments Its location in the definition.
	 * @param DataValue|null $current  Current definition, or null.
	 * @return array{0: DataValue, 1: list<array{code: string, pointer: string}>}
	 * @phpstan-param list<string> $segments
	 */
	public static function at( DataValue $value, array $segments, ?DataValue $current ): array {
		$cleaner = new self( $current );
		$clean   = $cleaner->walk( $value, $segments );

		return array( $clean, $cleaner->warnings );
	}

	/**
	 * A cleaned value.
	 *
	 * @param DataValue $value    Value.
	 * @param string[]  $segments Location.
	 * @phpstan-param list<string> $segments
	 */
	private function walk( DataValue $value, array $segments ): DataValue {
		$type = $value->type();
		if ( ValueType::STRING === $type ) {
			return $this->text( $value, $segments );
		}

		if ( ValueType::LIST === $type ) {
			$items = array();
			foreach ( $value->list_items() as $index => $item ) {
				$items[] = $this->walk( $item, array_merge( $segments, array( (string) $index ) ) );
			}

			return DataValue::list_of( $items );
		}

		if ( ValueType::OBJECT !== $type ) {
			return $value;
		}

		$entries = array();
		foreach ( $value->object_entries() as list( $key, $member ) ) {
			$path = array_merge( $segments, array( $key ) );
			if ( str_contains( $key, OutputPolicy::WITHHELD ) ) {
				$this->warn( self::WITHHELD_REMOVED, $path );
				continue;
			}
			if ( OutputPolicy::exposes( $key ) ) {
				$this->warn( self::ADDRESS_REMOVED, $path );
				continue;
			}
			$entries[] = array( $key, $this->walk( $member, $path ) );
		}

		return DataValue::object_from_entries( $entries );
	}

	/**
	 * A cleaned string.
	 *
	 * @param DataValue $value    String value.
	 * @param string[]  $segments Location.
	 * @phpstan-param list<string> $segments
	 */
	private function text( DataValue $value, array $segments ): DataValue {
		$text = $value->raw();
		if ( ! is_string( $text ) ) {
			return $value;
		}

		if ( str_contains( $text, OutputPolicy::WITHHELD ) ) {
			$real = null === $this->current ? null : JsonPointer::get( $this->current, $segments );
			$was  = null === $real ? null : $real->raw();
			if ( OutputPolicy::WITHHELD === $text && null !== $real && ValueType::STRING === $real->type() && is_string( $was ) && OutputPolicy::exposes( $was ) ) {
				return $real;
			}

			$this->warn( self::WITHHELD_REMOVED, $segments );

			return DataValue::string( '' );
		}

		if ( OutputPolicy::exposes( $text ) ) {
			$this->warn( self::ADDRESS_REMOVED, $segments );

			return DataValue::string( '' );
		}

		return $value;
	}

	/**
	 * Adds a warning.
	 *
	 * @param string   $code     Code.
	 * @param string[] $segments Location.
	 * @phpstan-param list<string> $segments
	 */
	private function warn( string $code, array $segments ): void {
		$this->warnings[] = array(
			'code'    => $code,
			'pointer' => OutputPolicy::exposes( JsonPointer::of( $segments ) ) ? OutputPolicy::WITHHELD : JsonPointer::of( $segments ),
		);
	}
}
