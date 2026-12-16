<?php
/**
 * JSON serialization error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Json;

use DomainException;

/**
 * Value that cannot be serialized: a stable error code and the JSON Pointer of the value.
 */
final class JsonEncodeException extends DomainException {

	/**
	 * Constructor.
	 *
	 * @param string $code    Stable error code.
	 * @param string $pointer RFC 6901 JSON Pointer.
	 */
	public function __construct( string $code, public readonly string $pointer ) {
		parent::__construct( $code );
	}
}
