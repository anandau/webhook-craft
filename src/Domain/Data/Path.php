<?php
/**
 * JSON Pointer path.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Data;

/**
 * Immutable location inside a JSON document, rendered as an RFC 6901 JSON Pointer.
 *
 * Used for validation and evaluation errors so they identify where a problem is without
 * repeating the offending value.
 */
final class Path {

	/**
	 * Segments: object keys (strings) and list indexes (integers).
	 *
	 * @var list<string|int>
	 */
	private readonly array $segments;

	/**
	 * Constructor.
	 *
	 * @param array $segments Segments.
	 *
	 * @phpstan-param list<string|int> $segments
	 */
	private function __construct( array $segments ) {
		$this->segments = $segments;
	}

	/**
	 * The document root (pointer "").
	 */
	public static function root(): self {
		return new self( array() );
	}

	/**
	 * A child path.
	 *
	 * @param string|int $segment Object key or list index.
	 */
	public function with( string|int $segment ): self {
		$segments   = $this->segments;
		$segments[] = $segment;

		return new self( $segments );
	}

	/**
	 * Segments.
	 *
	 * @return list<string|int>
	 */
	public function segments(): array {
		return $this->segments;
	}

	/**
	 * RFC 6901 JSON Pointer, for example `/payload/entries/0/value`.
	 */
	public function to_pointer(): string {
		$pointer = '';
		foreach ( $this->segments as $segment ) {
			$pointer .= '/' . str_replace( array( '~', '/' ), array( '~0', '~1' ), (string) $segment );
		}

		return $pointer;
	}
}
