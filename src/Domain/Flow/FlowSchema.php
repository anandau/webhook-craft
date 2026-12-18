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
	 * HTTP methods and authentication types a destination may use. Checked on publish and
	 * again when a frozen request is read back before sending (ADR-0017).
	 */
	public const METHODS              = array( 'POST', 'PUT', 'PATCH', 'DELETE', 'GET' );
	public const AUTHENTICATION_TYPES = array( 'none', 'bearer', 'basic', 'api_key_header' );

	/**
	 * Structural bounds shared by the JSON Schema and the PHP validator (ADR-0007, ADR-0012).
	 */
	public const MAX_OBJECT_ENTRIES          = 256;
	public const MAX_ARRAY_ITEMS             = 256;
	public const MAX_TEMPLATE_CHARACTERS     = 4096;
	public const MAX_KEY_CHARACTERS          = 256;
	public const MAX_OPTION_PROPERTIES       = 32;
	public const MAX_CREDENTIAL_ALIAS_LENGTH = 100;
	public const MIN_TIMEOUT_SECONDS         = 1;

	/**
	 * Engine resource limits (ADR-0011, ADR-0012). Proposed engineering defaults.
	 */
	public const MAX_JSON_DEPTH        = 64;
	public const MAX_JSON_VALUES       = 20000;
	public const MAX_VALIDATION_ERRORS = 50;
	public const MAX_EVALUATION_DEPTH  = 32;
	public const MAX_TRACE_ENTRIES     = 1000;

	/**
	 * Bytes of text one evaluation may create (templates and transform results), checked
	 * before the text is kept: eight times the encoded body limit (ADR-0014). Provisional,
	 * like the other limits.
	 */
	public const MAX_EVALUATION_DATA_BYTES = 4194304;

	/**
	 * Raw JSON input accepted before decoding: a whitespace guard. The configuration limit
	 * (MAX_CONFIG_BYTES) applies to the canonical compact serialization, identically for JSON
	 * input and for directly constructed definitions (ADR-0012).
	 */
	public const MAX_CONFIG_INPUT_BYTES = 1048576;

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
