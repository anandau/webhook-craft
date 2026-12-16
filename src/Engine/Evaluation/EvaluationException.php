<?php
/**
 * Evaluation error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use DomainException;
use Throwable;
use WPVibes\WebhookCraft\Domain\Data\Path;

/**
 * Runtime evaluation failure: a stable error code and the JSON Pointer of the node being
 * evaluated. Values are never included, so the error is safe to log and show.
 */
final class EvaluationException extends DomainException {

	/**
	 * JSON Pointer of the failing node.
	 *
	 * @var string
	 */
	public readonly string $pointer;

	/**
	 * Constructor.
	 *
	 * @param string         $code     Stable error code.
	 * @param Path           $path     Location of the failing node.
	 * @param Throwable|null $previous Underlying cause, for diagnostics only.
	 */
	public function __construct( string $code, Path $path, ?Throwable $previous = null ) {
		parent::__construct( $code, 0, $previous );
		$this->pointer = $path->to_pointer();
	}
}
