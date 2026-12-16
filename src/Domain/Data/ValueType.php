<?php
/**
 * Value type enumeration.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

/**
 * Serializable value types of the typed data model (ARCHITECTURE.md §5).
 *
 * "Missing" is intentionally not a member: it is an internal sentinel represented by
 * DataValue::missing() and can never be serialized into a payload.
 */
enum ValueType: string {
	case STRING   = 'string';
	case INTEGER  = 'integer';
	case DECIMAL  = 'decimal';
	case BOOLEAN  = 'boolean';
	case DATETIME = 'datetime';
	case NULL     = 'null';
	case OBJECT   = 'object';
	case LIST     = 'array';
}
