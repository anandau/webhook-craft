<?php
/**
 * Node result.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;

/**
 * The value of an evaluated node, with what a map or filter over it needs to know.
 *
 * - `item_type` and `item_schema` describe the elements of a list, when declared. They come
 *   from a field declaration, survive a filter and an empty transform chain, and are dropped
 *   by any executed transform, a map or a fallback value (ADR-0012), exactly as the validator
 *   infers them.
 * - `sensitivity` is the highest sensitivity of the data the value was derived from, including
 *   a map's source and a filter's source and condition operands. It decides whether the trace
 *   may preview the value (ADR-0014).
 */
final class NodeResult {

	/**
	 * Constructor.
	 *
	 * @param DataValue                  $value       Value, possibly missing.
	 * @param Sensitivity                $sensitivity Highest sensitivity of the data it was built from.
	 * @param ValueType|null             $item_type   Declared element type, or null.
	 * @param list<FieldDefinition>|null $item_schema Declared element fields, or null.
	 */
	public function __construct(
		public readonly DataValue $value,
		public readonly Sensitivity $sensitivity = Sensitivity::STANDARD,
		public readonly ?ValueType $item_type = null,
		public readonly ?array $item_schema = null
	) {
	}
}
