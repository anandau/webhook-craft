<?php
/**
 * JSON decoding error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Json;

use DomainException;

/**
 * Rejected JSON input: a stable error code and the byte offset where decoding stopped.
 * The message is the code; input content is never included.
 */
final class JsonDecodeException extends DomainException {

	/**
	 * Constructor.
	 *
	 * @param string $code   Stable error code.
	 * @param int    $offset Byte offset in the input.
	 */
	public function __construct( string $code, public readonly int $offset ) {
		parent::__construct( $code );
	}
}
