<?php
/**
 * One reply from a model.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

/**
 * A model's reply text and where it came from. The text is untrusted input.
 */
final class ModelReply {

	/**
	 * Constructor.
	 *
	 * @param string $text              Reply text.
	 * @param string $provider_id       Provider ID, such as `anthropic`.
	 * @param string $provider_name     Provider name to show.
	 * @param string $model_id          Model ID.
	 * @param int    $prompt_tokens     Input tokens counted by the provider.
	 * @param int    $completion_tokens Output tokens counted by the provider.
	 */
	public function __construct(
		public readonly string $text,
		public readonly string $provider_id,
		public readonly string $provider_name,
		public readonly string $model_id,
		public readonly int $prompt_tokens,
		public readonly int $completion_tokens
	) {
	}
}
