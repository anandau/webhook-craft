<?php
/**
 * Field reference.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Data;

use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Registry\StableId;

/**
 * Parsed `ref` of a field node or template token (ARCHITECTURE.md §6.3).
 *
 * - `root`: a registered catalog field ID with two or more segments (`order.billing.phone`).
 * - `item`: `item.<field>`, a field of the current collection element (map/filter only).
 * - `index`: the zero-based index of the current element (map/filter only).
 *
 * No other syntax exists: no brackets, calls, deeper item paths or a bare `item`.
 */
final class FieldReference {

	public const ROOT  = 'root';
	public const ITEM  = 'item';
	public const INDEX = 'index';

	/**
	 * Constructor.
	 *
	 * @param string $kind     ROOT, ITEM or INDEX.
	 * @param string $field_id Root field ID, item field ID, or `index`.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $field_id
	) {
	}

	/**
	 * Parses a reference.
	 *
	 * @param string $reference Reference text.
	 * @throws InvalidArgumentException When the reference is not valid syntax.
	 */
	public static function parse( string $reference ): self {
		if ( 'index' === $reference ) {
			return new self( self::INDEX, 'index' );
		}

		if ( str_starts_with( $reference, 'item.' ) ) {
			$field = substr( $reference, 5 );
			if ( StableId::is_simple( $field ) ) {
				return new self( self::ITEM, $field );
			}

			throw new InvalidArgumentException( 'webhook_craft_invalid_reference' );
		}

		if ( StableId::is_namespaced( $reference ) ) {
			return new self( self::ROOT, $reference );
		}

		throw new InvalidArgumentException( 'webhook_craft_invalid_reference' );
	}

	/**
	 * Whether this reference needs a map/filter scope.
	 */
	public function is_scoped(): bool {
		return self::ROOT !== $this->kind;
	}
}
