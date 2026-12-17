<?php
/**
 * Compilation result.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Payload;

use LogicException;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;

/**
 * Outcome of compiling one flow for one event: whether its conditions matched and, if so,
 * the typed payload and the highest sensitivity of the data it was built from.
 *
 * The payload is a typed value. The request planner (Phase 2) serializes it for the chosen
 * body format; JSON bodies use `JsonSerializer::for_payloads()`.
 */
final class CompilationResult {

	/**
	 * Constructor.
	 *
	 * @param bool           $matched     Whether the conditions matched.
	 * @param DataValue|null $payload     Payload when matched.
	 * @param Sensitivity    $sensitivity Highest sensitivity of the payload's data.
	 */
	private function __construct(
		public readonly bool $matched,
		private readonly ?DataValue $payload,
		public readonly Sensitivity $sensitivity
	) {
	}

	/**
	 * Conditions did not match: no payload was compiled.
	 */
	public static function not_matched(): self {
		return new self( false, null, Sensitivity::STANDARD );
	}

	/**
	 * Conditions matched and the payload was compiled.
	 *
	 * @param DataValue   $payload     Payload; never missing.
	 * @param Sensitivity $sensitivity Highest sensitivity of its data.
	 */
	public static function matched( DataValue $payload, Sensitivity $sensitivity ): self {
		return new self( true, $payload, $sensitivity );
	}

	/**
	 * The compiled payload.
	 *
	 * @throws LogicException When the conditions did not match.
	 */
	public function payload(): DataValue {
		if ( null === $this->payload ) {
			throw new LogicException( 'webhook_craft_not_matched' );
		}

		return $this->payload;
	}
}
