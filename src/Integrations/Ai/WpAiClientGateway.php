<?php
/**
 * WordPress AI Client adapter.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use Throwable;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WP_Error;

/**
 * The only class that calls `wp_ai_client_prompt()` (WordPress 7.0+; ADR-0032 §2).
 *
 * - The provider and its key come from core's Settings › Connectors; the plugin stores none.
 * - The request sets a system instruction, a JSON reply schema, an output token limit and a
 *   timeout. It never sets abilities, function declarations or web search, so the model gets
 *   no tools.
 * - Core returns a WP_Error instead of throwing. Each error becomes an AiFailure code; the
 *   provider's message is never passed on, because it can repeat prompt text.
 */
final class WpAiClientGateway implements ModelGateway {

	/**
	 * Sends a request and returns the reply.
	 *
	 * @param ModelRequest $request Request.
	 * @throws AiFailure When no reply was received.
	 */
	public function generate( ModelRequest $request ): ModelReply {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			AiFailure::raise( AiFailure::UNAVAILABLE );
		}

		try {
			$result = wp_ai_client_prompt( $request->prompt )
				->using_system_instruction( $request->system )
				->using_max_tokens( $request->max_tokens )
				->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => $request->timeout ) ) )
				->as_json_response( $request->schema )
				->generate_text_result();
		} catch ( Throwable $e ) {
			AiFailure::raise( AiFailure::PROVIDER );
		}

		if ( $result instanceof WP_Error ) {
			AiFailure::raise( self::code( $result ) );
		}

		if ( ! $result instanceof GenerativeAiResult ) {
			AiFailure::raise( AiFailure::PROVIDER );
		}

		try {
			$text     = $result->toText();
			$provider = $result->getProviderMetadata();
			$usage    = $result->getTokenUsage();

			return new ModelReply(
				$text,
				$provider->getId(),
				$provider->getName(),
				$result->getModelMetadata()->getId(),
				$usage->getPromptTokens(),
				$usage->getCompletionTokens()
			);
		} catch ( Throwable $e ) {
			// No text candidate, such as a reply that was only a refusal.
			AiFailure::raise( AiFailure::OUTPUT );
		}
	}

	/**
	 * The failure code for a core error.
	 *
	 * @param WP_Error $error Error.
	 */
	private static function code( WP_Error $error ): string {
		$code = $error->get_error_code();
		if ( 'prompt_prevented' === $code ) {
			return AiFailure::BLOCKED;
		}

		// Core reports a timeout as a network error; its message is the transport's, which
		// names the timeout and never holds prompt text.
		if ( 'prompt_network_error' === $code && 1 === preg_match( '/time[ds]?[ -]?out/i', $error->get_error_message() ) ) {
			return AiFailure::TIMEOUT;
		}

		return AiFailure::PROVIDER;
	}
}
