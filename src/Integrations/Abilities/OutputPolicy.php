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
	 * Whether a text holds a URL or an email address. JSON escapes (`\/`, `\u0040`) are read
	 * as the characters they stand for.
	 *
	 * @param string $text Text.
	 */
	public static function exposes( string $text ): bool {
		$plain = str_ireplace( array( '\\/', '\\u002f', '\\u0040' ), array( '/', '/', '@' ), $text );

		return 1 === preg_match( self::PATTERN, $plain );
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
