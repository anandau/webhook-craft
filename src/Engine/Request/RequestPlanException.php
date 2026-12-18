<?php
/**
 * Request planning error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Request;

use DomainException;

/**
 * The request could not be planned: a stable `webhook_craft_*` code and the JSON Pointer of
 * the definition member at fault. Never carries a URL, header value or payload data.
 */
final class RequestPlanException extends DomainException {

	/**
	 * Shape of a stable error code.
	 */
	private const CODE_PATTERN = '/^webhook_craft_[a-z0-9]+(?:_[a-z0-9]+)*\z/';

	/**
	 * JSON Pointer of the member at fault.
	 *
	 * @var string
	 */
	public readonly string $pointer;

	/**
	 * Constructor.
	 *
	 * @param string $code    Stable error code.
	 * @param string $pointer JSON Pointer.
	 */
	private function __construct( string $code, string $pointer ) {
		parent::__construct( 1 === preg_match( self::CODE_PATTERN, $code ) ? $code : 'webhook_craft_request_invalid' );
		$this->pointer = $pointer;
	}

	/**
	 * Throws an error with a stable code at a location.
	 *
	 * @param string $code    Stable error code.
	 * @param string $pointer JSON Pointer.
	 * @throws RequestPlanException Always.
	 */
	public static function raise( string $code, string $pointer ): never {
		$error = new self( $code, $pointer );

		throw $error;
	}
}
