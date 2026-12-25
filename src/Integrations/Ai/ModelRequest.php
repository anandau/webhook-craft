<?php
/**
 * One request to a model.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

/**
 * What the assistant asks a model: an instruction, the request text with its context, the
 * JSON shape of the reply, and the limits (ADR-0032 §3). No tools are ever offered.
 */
final class ModelRequest {

	/**
	 * Constructor.
	 *
	 * @param string               $system      System instruction.
	 * @param string               $prompt      Request text with its context.
	 * @param array<string, mixed> $schema      JSON Schema of the reply.
	 * @param int                  $max_tokens  Most output tokens.
	 * @param float                $timeout     Seconds to wait for the whole reply.
	 */
	public function __construct(
		public readonly string $system,
		public readonly string $prompt,
		public readonly array $schema,
		public readonly int $max_tokens,
		public readonly float $timeout
	) {
	}
}
