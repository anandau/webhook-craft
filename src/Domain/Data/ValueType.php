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
 *
 * `json_number` is output-only (ADR-0010): only `number.to_json_number` produces it, and only
 * the payload serializer writes it, as a bare number token. Fields, transformer inputs,
 * operators, configuration JSON and templates never carry it. DATA_TYPES lists every other
 * type.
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

	case JSON_NUMBER = 'json_number';

	/**
	 * Every type except the output-only `json_number`.
	 *
	 * @return list<ValueType>
	 */
	public static function data_types(): array {
		return array( self::STRING, self::INTEGER, self::DECIMAL, self::BOOLEAN, self::DATETIME, self::NULL, self::OBJECT, self::LIST );
	}
}
