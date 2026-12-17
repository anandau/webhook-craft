<?php
/**
 * Evaluation error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use DomainException;
use Exception;
use Throwable;
use WPVibes\WebhookCraft\Domain\Data\Path;

/**
 * Runtime evaluation failure: a stable error code and the JSON Pointer of the node being
 * evaluated. Values are never included and no underlying exception is chained, so neither
 * the message nor a logged exception chain can carry provider text or data (ADR-0012).
 *
 * Instances are created only through the factories, which accept nothing but a
 * `webhook_craft_*` code and a structural path (decision D5, PR #16). A message that is not
 * such a code is never kept.
 */
final class EvaluationException extends DomainException {

	/**
	 * Shape of a stable error code.
	 */
	private const CODE_PATTERN = '/^webhook_craft_[a-z0-9]+(?:_[a-z0-9]+)*\z/';

	/**
	 * Code used when a factory receives something that is not a stable code.
	 */
	public const GENERIC_CODE = 'webhook_craft_evaluation_failed';

	/**
	 * JSON Pointer of the failing node.
	 *
	 * @var string
	 */
	public readonly string $pointer;

	/**
	 * Constructor.
	 *
	 * @param string $code    Stable error code, already checked.
	 * @param string $pointer JSON Pointer of the failing node.
	 */
	private function __construct( string $code, string $pointer ) {
		parent::__construct( $code );
		$this->pointer = $pointer;
	}

	/**
	 * An error with a stable code at a location.
	 *
	 * @param string $code Stable error code. Anything else becomes {@see self::GENERIC_CODE}.
	 * @param Path   $path Location of the failing node.
	 */
	public static function at( string $code, Path $path ): self {
		return new self( self::is_code( $code ) ? $code : self::GENERIC_CODE, $path->to_pointer() );
	}

	/**
	 * An error built from another exception, keeping only a stable code.
	 *
	 * The other exception's message is kept only when it is an `Exception` (not an engine
	 * `Error`) whose message is a stable code. Its location, previous exceptions and any other
	 * text are discarded.
	 *
	 * @param Throwable $cause    Caught exception.
	 * @param string    $fallback Code to use otherwise.
	 * @param Path      $path     Location of the failing node.
	 */
	public static function from( Throwable $cause, string $fallback, Path $path ): self {
		$message = $cause instanceof Exception ? $cause->getMessage() : '';

		return self::at( self::is_code( $message ) ? $message : $fallback, $path );
	}

	/**
	 * Throws {@see self::at()}.
	 *
	 * @param string $code Stable error code.
	 * @param Path   $path Location of the failing node.
	 * @throws self Always.
	 */
	public static function raise( string $code, Path $path ): never {
		$failure = self::at( $code, $path );
		throw $failure;
	}

	/**
	 * Throws {@see self::from()}.
	 *
	 * @param Throwable $cause    Caught exception.
	 * @param string    $fallback Code to use otherwise.
	 * @param Path      $path     Location of the failing node.
	 * @throws self Always.
	 */
	public static function raise_from( Throwable $cause, string $fallback, Path $path ): never {
		$failure = self::from( $cause, $fallback, $path );
		throw $failure;
	}

	/**
	 * Whether a string is a stable error code.
	 *
	 * @param string $code Candidate.
	 */
	public static function is_code( string $code ): bool {
		return 1 === preg_match( self::CODE_PATTERN, $code );
	}
}
