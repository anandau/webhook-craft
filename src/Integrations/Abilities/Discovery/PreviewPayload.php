<?php
/**
 * The preview-payload tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WP_Error;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/preview-payload`: a candidate definition compiled against one of the plugin's
 * synthetic samples, with the same preview service the editor uses (PreviewFlow). Only
 * synthetic samples are accepted, and every field answers from synthetic values: nothing is
 * read from the site, not even its name or address (docs/AI_READINESS.md, ADR-0029).
 *
 * - A payload that holds personal fields is withheld, even from a synthetic sample.
 * - A payload that holds a URL or an email address, such as a sample permalink, is withheld
 *   too, and no other part of the answer holds one (OutputPolicy).
 * - The request summary has no URL, no header value and no body: the method, the header
 *   names, the content type, the authentication type and the timeout.
 * - Nothing is saved, queued or sent.
 */
final class PreviewPayload extends DiscoveryAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'preview-payload';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Preview a flow with a synthetic sample', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Builds the payload a Webhook Craft flow definition (JSON text) would send for one of the plugin\'s synthetic samples, with a trace of each step. Only synthetic samples are accepted; a payload with personal fields is withheld. Saves nothing and sends nothing.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'definition_json' => Schemas::json_text( __( 'The flow definition as JSON text.', 'webhook-craft' ) ),
				'sample'          => Schemas::id( __( 'Synthetic sample ID, such as synthetic.post.basic. Real records are not accepted.', 'webhook-craft' ) ),
			),
			array( 'definition_json', 'sample' )
		);
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			array(
				'valid'           => array( 'type' => 'boolean' ),
				'matched'         => array( 'type' => array( 'boolean', 'null' ) ),
				'payload_json'    => array( 'type' => array( 'string', 'null' ) ),
				'redacted'        => array( 'type' => 'boolean' ),
				'request'         => array( 'type' => array( 'object', 'null' ) ),
				'trace'           => Schemas::trace(),
				'trace_truncated' => array( 'type' => 'boolean' ),
				'warnings'        => Schemas::objects(),
				'errors'          => Schemas::errors(),
			)
		);
	}

	/**
	 * Runs.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RestServices         $services Services.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( array $input, RestServices $services ): array|WP_Error {
		$sample = is_string( $input['sample'] ?? null ) ? $input['sample'] : '';
		if ( ! self::synthetic( $sample, $services->samples ) ) {
			return AgentError::of( 'webhook_craft_agent_synthetic_only', 400 );
		}

		try {
			$definition = StrictJsonDecoder::for_configuration()->decode( is_string( $input['definition_json'] ?? null ) ? $input['definition_json'] : '' );
		} catch ( JsonDecodeException ) {
			return AgentError::of( 'webhook_craft_definition_unreadable', 400 );
		}

		return self::agent_view( $services->preview->run( $definition, SampleReference::fixture( $sample ), false, true ) );
	}

	/**
	 * A preview reduced to what an agent may see: the request summary loses its URL and body,
	 * a payload holding a URL or an email address is withheld, and no other string holds one.
	 *
	 * @param array<string, mixed> $preview Preview from PreviewFlow::run().
	 * @return array<string, mixed>
	 */
	public static function agent_view( array $preview ): array {
		$request = $preview['request'] ?? null;
		if ( is_array( $request ) ) {
			$request = array(
				'method'         => $request['method'] ?? null,
				'header_names'   => $request['header_names'] ?? array(),
				'content_type'   => $request['content_type'] ?? null,
				'authentication' => $request['authentication'] ?? null,
				'timeout'        => $request['timeout'] ?? null,
			);
		}

		$payload  = is_string( $preview['payload_json'] ?? null ) ? $preview['payload_json'] : null;
		$redacted = true === ( $preview['redacted'] ?? false );
		if ( null !== $payload && OutputPolicy::exposes( $payload ) ) {
			$payload  = null;
			$redacted = true;
		}

		return array(
			'valid'           => true === ( $preview['valid'] ?? false ),
			'matched'         => is_bool( $preview['matched'] ?? null ) ? $preview['matched'] : null,
			'payload_json'    => $payload,
			'redacted'        => $redacted,
			'request'         => OutputPolicy::scrub( $request ),
			'trace'           => OutputPolicy::scrub( is_array( $preview['trace'] ?? null ) ? $preview['trace'] : array() ),
			'trace_truncated' => true === ( $preview['trace_truncated'] ?? false ),
			'warnings'        => OutputPolicy::scrub( is_array( $preview['warnings'] ?? null ) ? $preview['warnings'] : array() ),
			'errors'          => OutputPolicy::scrub( is_array( $preview['errors'] ?? null ) ? $preview['errors'] : array() ),
		);
	}

	/**
	 * Whether a sample ID is one of the plugin's synthetic samples.
	 *
	 * @param string                               $sample  Sample ID.
	 * @param array<string, array<string, string>> $samples Synthetic sample labels by trigger.
	 */
	private static function synthetic( string $sample, array $samples ): bool {
		foreach ( $samples as $labels ) {
			if ( isset( $labels[ $sample ] ) ) {
				return true;
			}
		}

		return false;
	}
}
