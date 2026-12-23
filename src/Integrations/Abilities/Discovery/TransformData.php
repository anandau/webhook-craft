<?php
/**
 * The transform-data tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Discovery;

use WP_Error;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Integrations\WordPress\Triggers\PostPublished;
use WPVibes\WebhookCraft\Integrations\WordPress\Samples\PostSamples;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * `webhook-craft/transform-data`: a caller-supplied value passed through a transformer chain,
 * with the engine's own validation, types and limits. The value becomes a literal node in a
 * one-entry flow that the preview service compiles against a synthetic sample, so there is no
 * second transform engine (ARCHITECTURE.md §21). No site data is read; the output is computed
 * from the caller's own input only.
 *
 * Pointers in errors and the trace are given relative to the input: `/value` and
 * `/transforms/N`.
 *
 * Answers hold no URL and no email address (ADR-0029), even one the caller supplied: an
 * output that holds one is withheld (`output_withheld`, no output text), and any other
 * string that holds one is replaced (OutputPolicy).
 */
final class TransformData extends DiscoveryAbility {

	/**
	 * Where the chain sits in the flow built around it.
	 */
	private const NODE = '/payload/entries/0/value';

	/**
	 * Name.
	 */
	public function name(): string {
		return 'transform-data';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Run a transformer chain on a value', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Passes a value you supply (JSON text) through a chain of Webhook Craft transformers (a JSON list of {"id", "options"}) and returns the result as JSON text, or that it is missing, with a trace of each step. A result that holds a URL or an email address is withheld. Use synthetic values. Reads no site data and sends nothing.', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input(
			array(
				'value_json'      => Schemas::json_text( __( 'The input value as JSON text, such as "  Jane  " or 12.50.', 'webhook-craft' ) ),
				'transforms_json' => Schemas::json_text( __( 'The chain as a JSON list, such as [{"id":"text.trim","options":{}}].', 'webhook-craft' ) ),
			),
			array( 'value_json', 'transforms_json' )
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
				'output_json'     => array( 'type' => array( 'string', 'null' ) ),
				'output_missing'  => array( 'type' => 'boolean' ),
				'output_withheld' => array( 'type' => 'boolean' ),
				'trace'           => Schemas::trace(),
				'trace_truncated' => array( 'type' => 'boolean' ),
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
		$value_json      = is_string( $input['value_json'] ?? null ) ? $input['value_json'] : '';
		$transforms_json = is_string( $input['transforms_json'] ?? null ) ? $input['transforms_json'] : '';

		// Each text must be exactly one JSON value before it is placed in the flow, so neither
		// can change the flow around it.
		try {
			StrictJsonDecoder::for_configuration()->decode( $value_json );
			$transforms = StrictJsonDecoder::for_configuration()->decode( $transforms_json );
		} catch ( JsonDecodeException ) {
			return AgentError::of( 'webhook_craft_definition_unreadable', 400 );
		}

		if ( ValueType::LIST !== $transforms->type() ) {
			return self::outcome( false, null, false, array(), false, array( self::error( 'webhook_craft_invalid_type', '/transforms' ) ) );
		}

		$flow = '{"schema_version":1,"trigger":{"id":' . wp_json_encode( PostPublished::ID ) . ',"options":{}},"conditions":null,'
			. '"payload":{"kind":"object","entries":[{"key":"value","value":{"kind":"literal","value":' . $value_json . ',"transforms":' . $transforms_json . ',"on_missing":"omit"}}]},'
			. '"destination":{"url":"https://example.com/","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},'
			. '"delivery":{"max_attempts":1,"retry_mode":"safe_only","missing_value_policy":"error"}}';

		try {
			$definition = StrictJsonDecoder::for_configuration()->decode( $flow );
		} catch ( JsonDecodeException ) {
			return AgentError::of( 'webhook_craft_definition_unreadable', 400 );
		}

		$preview = $services->preview->run( $definition, SampleReference::fixture( PostSamples::BASIC ), false, true );
		$errors  = array();
		foreach ( is_array( $preview['errors'] ?? null ) ? $preview['errors'] : array() as $error ) {
			if ( is_array( $error ) && is_string( $error['code'] ?? null ) ) {
				$errors[] = self::error( $error['code'], self::pointer( is_string( $error['pointer'] ?? null ) ? $error['pointer'] : '' ) );
			}
		}

		$trace = array();
		foreach ( is_array( $preview['trace'] ?? null ) ? $preview['trace'] : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['pointer'] ?? null ) && str_starts_with( $entry['pointer'], self::NODE ) ) {
				$trace[] = array( 'pointer' => self::pointer( $entry['pointer'] ) ) + $entry;
			}
		}

		$payload   = $preview['payload_json'] ?? null;
		$truncated = true === ( $preview['trace_truncated'] ?? false );
		if ( array() !== $errors || ! is_string( $payload ) ) {
			$valid = true === ( $preview['valid'] ?? false ) && array() === $errors;

			return self::outcome( $valid, null, false, $trace, $truncated, $errors );
		}

		// The payload is the compact serialization of `{"value": …}`, or `{}` when the chain
		// left the value missing.
		$output = '{}' === $payload ? null : ( str_starts_with( $payload, '{"value":' ) && str_ends_with( $payload, '}' ) ? substr( $payload, 9, -1 ) : null );
		if ( '{}' !== $payload && null === $output ) {
			return AgentError::of( 'webhook_craft_agent_failed', 500 );
		}

		$missing = null === $output;
		if ( null !== $output && OutputPolicy::exposes( $output ) ) {
			return self::outcome( true, null, false, $trace, $truncated, array(), true );
		}

		return self::outcome( true, $output, $missing, $trace, $truncated, array() );
	}

	/**
	 * A pointer into the built flow, made relative to the input.
	 *
	 * @param string $pointer Pointer.
	 */
	private static function pointer( string $pointer ): string {
		if ( str_starts_with( $pointer, self::NODE . '/transforms' ) ) {
			return substr( $pointer, strlen( self::NODE ) );
		}

		return str_starts_with( $pointer, self::NODE . '/value' ) ? substr( $pointer, strlen( self::NODE ) ) : ( str_starts_with( $pointer, self::NODE ) ? '/value' : '' );
	}

	/**
	 * A safe error.
	 *
	 * @param string $code    Code.
	 * @param string $pointer Pointer.
	 * @return array{code: string, pointer: string}
	 */
	private static function error( string $code, string $pointer ): array {
		return array(
			'code'    => $code,
			'pointer' => $pointer,
		);
	}

	/**
	 * The answer.
	 *
	 * @param bool                       $valid     Whether the chain is valid.
	 * @param string|null                $output    Output JSON text.
	 * @param bool                       $missing   Whether the output is missing.
	 * @param list<array<string, mixed>> $trace     Trace.
	 * @param bool                       $truncated Whether the trace was truncated.
	 * @param list<array<string, mixed>> $errors    Errors.
	 * @param bool                       $withheld  Whether the output was withheld because it
	 *                                              holds a URL or an email address.
	 * @return array<string, mixed>
	 */
	private static function outcome( bool $valid, ?string $output, bool $missing, array $trace, bool $truncated, array $errors, bool $withheld = false ): array {
		return array(
			'valid'           => $valid,
			'output_json'     => $output,
			'output_missing'  => $missing,
			'output_withheld' => $withheld,
			'trace'           => OutputPolicy::scrub( $trace ),
			'trace_truncated' => $truncated,
			'errors'          => OutputPolicy::scrub( $errors ),
		);
	}
}
