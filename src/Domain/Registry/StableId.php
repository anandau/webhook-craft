<?php
/**
 * Stable identifier rules.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Registry;

/**
 * Validates stable registry identifiers.
 *
 * Stable IDs are part of the saved AST, REST and agent contracts; renaming one requires a
 * migration (ARCHITECTURE.md §5.1, §19). Namespaced IDs such as `wc.order.submitted` or
 * `text.trim` use lowercase dot-separated segments. Operator IDs such as `not_equals` are a
 * single segment. Field references follow the namespaced form plus the scoped `item.*` and
 * `index` names.
 */
final class StableId {

	public const MAX_LENGTH = 100;

	private const SEGMENT = '[a-z][a-z0-9_]*';

	/**
	 * Whether the ID is a namespaced ID (two or more segments), e.g. `phone.normalize`.
	 *
	 * @param string $id Candidate ID.
	 */
	public static function is_namespaced( string $id ): bool {
		return strlen( $id ) <= self::MAX_LENGTH
			&& 1 === preg_match( '/^' . self::SEGMENT . '(\.' . self::SEGMENT . ')+\z/', $id );
	}

	/**
	 * Whether the ID is a single-segment ID, e.g. `not_equals`.
	 *
	 * @param string $id Candidate ID.
	 */
	public static function is_simple( string $id ): bool {
		return strlen( $id ) <= self::MAX_LENGTH
			&& 1 === preg_match( '/^' . self::SEGMENT . '\z/', $id );
	}
}
