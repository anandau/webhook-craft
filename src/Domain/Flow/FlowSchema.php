<?php
/**
 * Flow definition schema contract.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Flow;

/**
 * Versioned flow definition (AST) contract and its default safety caps (ARCHITECTURE.md §7).
 *
 * The structural JSON Schema lives at schema/flow-definition.v1.schema.json and is shared by
 * the admin UI, REST and future agents. Limits that JSON Schema cannot express (total nodes,
 * depth, evaluation budget, encoded sizes) are enforced by the PHP validator, which is
 * authoritative. Caps are proposed defaults and may be revised after measurement.
 */
final class FlowSchema {

	public const CURRENT_VERSION = 1;

	public const SCHEMA_FILE = 'schema/flow-definition.v1.schema.json';

	public const MAX_CONFIG_BYTES        = 262144;
	public const MAX_NODES               = 256;
	public const MAX_DEPTH               = 12;
	public const MAX_TRANSFORMS_PER_NODE = 12;
	public const MAX_LIST_ELEMENTS       = 500;
	public const MAX_EVALUATION_OPS      = 5000;
	public const MAX_BODY_BYTES          = 524288;
	public const MAX_HEADERS             = 64;
	public const MAX_QUERY_PARAMETERS    = 64;
	public const MAX_HEADER_BYTES        = 2048;
	public const MAX_URL_BYTES           = 2048;
	public const MAX_CONDITION_DEPTH     = 5;
	public const MAX_CONDITION_RULES     = 50;
	public const MIN_ATTEMPTS            = 1;
	public const MAX_ATTEMPTS            = 8;
	public const DEFAULT_ATTEMPTS        = 5;
	public const MAX_TIMEOUT_SECONDS     = 30;
	public const DEFAULT_TIMEOUT_SECONDS = 15;

	/**
	 * Largest magnitude of a JSON number in configuration (ADR-0009): the JavaScript safe
	 * integer range, so definitions round-trip losslessly through the admin UI. Fractional
	 * configuration numbers are not allowed; use decimal strings with `type.decimal`.
	 */
	public const MAX_SAFE_JSON_INTEGER = 9007199254740991;
	public const MIN_SAFE_JSON_INTEGER = -9007199254740991;

	/**
	 * Object keys rejected everywhere to prevent prototype pollution in JavaScript consumers.
	 */
	public const RESERVED_KEYS = array( '__proto__', 'constructor', 'prototype' );
}
