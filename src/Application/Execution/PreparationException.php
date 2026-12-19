<?php
/**
 * A test send that cannot be prepared.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use RuntimeException;

/**
 * Why a test send could not be prepared: a stable code and a JSON pointer into the definition
 * ('' for the whole flow or the sample). It never carries a value.
 */
final class PreparationException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param string $code    Stable code.
	 * @param string $pointer JSON pointer.
	 */
	public function __construct( string $code, public readonly string $pointer = '' ) {
		parent::__construct( $code );
	}

	/**
	 * Throws a preparation failure.
	 *
	 * @param string $code    Stable code.
	 * @param string $pointer JSON pointer.
	 * @throws PreparationException Always.
	 */
	public static function raise( string $code, string $pointer = '' ): never {
		$error = new self( $code, $pointer );

		throw $error;
	}
}
