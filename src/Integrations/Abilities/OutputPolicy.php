<?php
/**
 * What an agent answer may hold.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

/**
 * The last check on a preview before it reaches an agent (ADR-0029): answers hold no URL and
 * no email address. The preview already reads nothing from the site and withholds personal
 * payloads; this check also covers values the sample or the definition itself supplies,
 * such as a sample permalink.
 *
 * - A payload text that holds a URL or an email address is withheld whole.
 * - Any other string in the answer (trace, warnings, errors) that holds one is replaced.
 */
final class OutputPolicy {

	/**
	 * What replaces a withheld string.
	 */
	public const WITHHELD = '[withheld]';

	/**
	 * A scheme and `//`, a `www.` host, or an address with `@` and a dotted domain.
	 */
	private const PATTERN = '~[a-z][a-z0-9+.\-]*://|//[a-z0-9\-]+\.[a-z]|\bwww\.[a-z0-9\-]|[^\s"\'<>@]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)+~i';

	/**
	 * Whether a text holds a URL or an email address. JSON escapes (`\/`, `\u0040`) and JSON
	 * Pointer escapes (`~1`) are read as the characters they stand for.
	 *
	 * @param string $text Text.
	 */
	public static function exposes( string $text ): bool {
		$plain = str_ireplace( array( '\\/', '\\u002f', '\\u0040', '~1' ), array( '/', '/', '@', '/' ), $text );

		return 1 === preg_match( self::PATTERN, $plain );
	}

	/**
	 * Validation issues safe for an agent: each JSON Pointer segment that holds a URL or an
	 * email address, read without its pointer escapes, is replaced by `[withheld]`. The rest of
	 * the location stays, so the issue can still be found. A draft may hold any object key, and
	 * a key is part of the pointer.
	 *
	 * @param list<array<string, mixed>> $issues Issues as `FlowValidationError::to_array()` gives them.
	 * @return list<array<string, mixed>>
	 */
	public static function issues( array $issues ): array {
		$safe = array();
		foreach ( $issues as $issue ) {
			$pointer = $issue['pointer'] ?? null;
			if ( is_string( $pointer ) && '' !== $pointer ) {
				$segments = explode( '/', $pointer );
				foreach ( $segments as $index => $segment ) {
					if ( self::exposes( str_replace( array( '~1', '~0' ), array( '/', '~' ), $segment ) ) ) {
						$segments[ $index ] = self::WITHHELD;
					}
				}
				$issue['pointer'] = implode( '/', $segments );
			}
			$safe[] = $issue;
		}

		return $safe;
	}

	/**
	 * A value with every string that holds a URL or an email address replaced, keys included.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function scrub( mixed $value ): mixed {
		if ( is_string( $value ) ) {
			return self::exposes( $value ) ? self::WITHHELD : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean[ is_string( $key ) && self::exposes( $key ) ? self::WITHHELD : $key ] = self::scrub( $item );
		}

		return $clean;
	}
}
