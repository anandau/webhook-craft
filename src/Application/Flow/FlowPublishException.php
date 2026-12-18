<?php
/**
 * Rejected publish or enable.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Flow;

use RuntimeException;
use WPVibes\WebhookCraft\Domain\Validation\ValidationError;
use WPVibes\WebhookCraft\Domain\Validation\ValidationResult;

/**
 * A definition that cannot be published or enabled. The message is
 * `webhook_craft_definition_invalid`; the path-addressed errors (codes and pointers only,
 * never values) are in `$result`.
 */
final class FlowPublishException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param ValidationResult $result Errors.
	 */
	public function __construct( public readonly ValidationResult $result ) {
		parent::__construct( 'webhook_craft_definition_invalid' );
	}

	/**
	 * Throws for a validation result.
	 *
	 * @param ValidationResult $result Errors.
	 * @throws self Always.
	 */
	public static function raise( ValidationResult $result ): never {
		$failure = new self( $result );
		throw $failure;
	}

	/**
	 * Throws for one error.
	 *
	 * @param string   $code    Stable code.
	 * @param string   $pointer JSON Pointer.
	 * @param int|null $offset  Byte offset, for decoding errors.
	 * @throws self Always.
	 */
	public static function raise_one( string $code, string $pointer, ?int $offset = null ): never {
		self::raise( new ValidationResult( array( new ValidationError( $code, $pointer, $offset ) ) ) );
	}
}
