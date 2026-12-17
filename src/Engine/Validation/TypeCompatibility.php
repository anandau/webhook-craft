<?php
/**
 * Static type compatibility.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Validation;

/**
 * Outcome of a static compatibility check (ADR-0012).
 *
 * Only NEVER is a validation error. RUNTIME means some but not all possible types fit (a
 * nullable field, a polymorphic transform output, a list with unknown elements); the
 * evaluator (checkpoint 1B) checks the actual value and fails with a stable code instead of
 * coercing.
 */
enum TypeCompatibility: string {
	case ALWAYS  = 'always';
	case RUNTIME = 'runtime';
	case NEVER   = 'never';
}
