<?php
/**
 * Evaluation error.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Evaluation;

use DomainException;
use WPVibes\WebhookCraft\Domain\Data\Path;

/**
 * Runtime evaluation failure: a stable error code and the JSON Pointer of the node being
 * evaluated. Values are never included and no underlying exception is chained, so neither
 * the message nor a logged exception chain can carry provider text or data (ADR-0012).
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
	 * @param string $code Stable error code.
	 * @param Path   $path Location of the failing node.
	 */
	public function __construct( string $code, Path $path ) {
		parent::__construct( $code );
		$this->pointer = $path->to_pointer();
	}
}
