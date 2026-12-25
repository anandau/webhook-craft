<?php
/**
 * AI request failure.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use RuntimeException;

/**
 * An AI request that did not give a usable proposal (ADR-0032 §5). The message is always a
 * stable `webhook_craft_ai_*` code: never provider text, prompt text or model output.
 */
final class AiFailure extends RuntimeException {

	/**
	 * The assistant is not ready: see AiAvailability for why.
	 */
	public const UNAVAILABLE = 'webhook_craft_ai_unavailable';

	/**
	 * The site blocked the prompt (`wp_supports_ai` or `wp_ai_client_prevent_prompt`).
	 */
	public const BLOCKED = 'webhook_craft_ai_blocked';

	/**
	 * The provider did not answer in time.
	 */
	public const TIMEOUT = 'webhook_craft_ai_timeout';

	/**
	 * The provider could not be reached or refused the request.
	 */
	public const PROVIDER = 'webhook_craft_ai_provider_error';

	/**
	 * The user made the most requests allowed in the last hour.
	 */
	public const QUOTA = 'webhook_craft_ai_quota_reached';

	/**
	 * The reply was not a usable proposal, after the one corrective retry.
	 */
	public const OUTPUT = 'webhook_craft_ai_output_invalid';

	/**
	 * The request asked for something the assistant cannot propose for.
	 */
	public const TARGET = 'webhook_craft_ai_target_invalid';

	/**
	 * HTTP status of each code.
	 */
	public const STATUSES = array(
		self::UNAVAILABLE => 503,
		self::BLOCKED     => 503,
		self::TIMEOUT     => 504,
		self::PROVIDER    => 502,
		self::QUOTA       => 429,
		self::OUTPUT      => 502,
		self::TARGET      => 400,
	);

	/**
	 * A failure with one of the codes above; any other text becomes PROVIDER.
	 *
	 * @param string $code Code.
	 */
	public static function of( string $code ): self {
		return new self( isset( self::STATUSES[ $code ] ) ? $code : self::PROVIDER );
	}

	/**
	 * Throws of().
	 *
	 * @param string $code Code.
	 * @throws self Always.
	 */
	public static function raise( string $code ): never {
		$failure = self::of( $code );
		throw $failure;
	}

	/**
	 * The HTTP status.
	 */
	public function status(): int {
		return self::STATUSES[ $this->getMessage() ] ?? 502;
	}
}
