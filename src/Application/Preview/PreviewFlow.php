<?php
/**
 * Flow preview.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Preview;

use Closure;
use DateTimeZone;
use InvalidArgumentException;
use WPVibes\WebhookCraft\Domain\Contracts\ClockInterface;
use WPVibes\WebhookCraft\Domain\Contracts\EventFilterInterface;
use WPVibes\WebhookCraft\Domain\Contracts\TriggerInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Event\SampleReference;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationContext;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationException;
use WPVibes\WebhookCraft\Engine\Evaluation\EvaluationTrace;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Payload\FlowCompiler;
use WPVibes\WebhookCraft\Engine\Request\RequestPlan;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;
use WPVibes\WebhookCraft\Engine\Validation\FlowValidator;

/**
 * Compiles a definition against a sample, exactly as delivery would, and describes the request
 * it would plan (ARCHITECTURE.md §13, §14.2; ADR-0019). It never persists, enqueues or sends,
 * and reads no credential secret.
 *
 * - A synthetic sample answers from fixture values; a record sample reads the site, and the
 *   caller must already have checked the user may read that record.
 * - The URL is masked to its scheme, host and port; header values are not shown.
 * - A payload from a real record that holds personal fields is withheld unless the caller may
 *   reveal sensitive values. The trace never holds raw values (ADR-0014).
 * - The agent tools withhold a payload that holds personal fields from a synthetic sample too,
 *   and use an isolated catalog that reads nothing from the site (ADR-0029), so no
 *   personal-looking or site value reaches an agent.
 */
final class PreviewFlow {

	/**
	 * Constructor.
	 *
	 * @param Closure        $catalog_for Catalog for a sample: `fn (SampleReference, bool $isolated): EngineCatalog`;
	 *                                    an isolated catalog reads nothing from the site.
	 * @param array          $triggers    Triggers by ID.
	 * @param ClockInterface $clock       Clock.
	 * @param string         $locale      Site locale.
	 * @param DateTimeZone   $timezone    Site time zone.
	 * @phpstan-param Closure(SampleReference, bool): EngineCatalog $catalog_for
	 * @phpstan-param array<string, TriggerInterface> $triggers
	 */
	public function __construct(
		private readonly Closure $catalog_for,
		private readonly array $triggers,
		private readonly ClockInterface $clock,
		private readonly string $locale,
		private readonly DateTimeZone $timezone
	) {
	}

	/**
	 * Runs a preview.
	 *
	 * @param DataValue       $definition Definition, possibly an unfinished draft.
	 * @param SampleReference $sample     Sample.
	 * @param bool            $reveal     Whether personal values from a real record may be shown.
	 * @param bool            $withhold   For the agent tools: a payload with personal fields is
	 *                                    withheld even from a synthetic sample, and the catalog
	 *                                    is isolated, so no provider reads the site.
	 * @return array<string, mixed>
	 */
	public function run( DataValue $definition, SampleReference $sample, bool $reveal, bool $withhold = false ): array {
		$catalog = ( $this->catalog_for )( $sample, $withhold );
		$result  = ( new FlowValidator( $catalog ) )->validate( $definition );
		if ( ! $result->is_valid() ) {
			return self::outcome( false, null, errors: array_map( static fn ( $error ): array => $error->to_array(), $result->errors() ) );
		}

		$trigger_id = $definition->object_get( 'trigger' )->object_get( 'id' )->raw();
		$trigger    = is_string( $trigger_id ) ? ( $this->triggers[ $trigger_id ] ?? null ) : null;
		if ( null === $trigger ) {
			return self::outcome( true, null, errors: array( self::error( 'webhook_craft_trigger_unavailable', '/trigger/id' ) ) );
		}

		try {
			$event = $trigger->sample( $sample );
		} catch ( InvalidArgumentException ) {
			return self::outcome( true, null, errors: array( self::error( 'webhook_craft_sample_unavailable', '' ) ) );
		}

		if ( $trigger instanceof EventFilterInterface && ! $trigger->accepts( $event, $definition->object_get( 'trigger' )->object_get( 'options' ) ) ) {
			return self::outcome( true, false, warnings: array( array( 'code' => 'webhook_craft_sample_excluded_by_trigger_options' ) ) );
		}

		// Step values are shown for made-up sample data only, never for a real record or the
		// agent tools (ADR-0014 §5 amendment).
		$trace   = new EvaluationTrace( FlowSchema::MAX_TRACE_ENTRIES, $sample->is_synthetic() && ! $withhold );
		$context = EvaluationContext::create( $this->clock, $this->locale, $this->timezone, $trace );

		try {
			$compiled = ( new FlowCompiler( $catalog ) )->compile( $definition, new ResolutionContext( $event ), $context );
		} catch ( EvaluationException $e ) {
			return self::outcome( true, null, $trace, errors: array( self::error( $e->getMessage(), $e->pointer ) ) );
		}

		if ( ! $compiled->matched ) {
			return self::outcome( true, false, $trace );
		}

		$redacted = ( $withhold || ! $sample->is_synthetic() ) && ! $reveal && Sensitivity::PERSONAL === $compiled->sensitivity;

		try {
			$plan = RequestPlanner::plan( $definition, $compiled );
		} catch ( RequestPlanException $e ) {
			return self::outcome( true, true, $trace, $redacted ? null : $compiled->payload(), redacted: $redacted, errors: array( self::error( $e->getMessage(), $e->pointer ) ) );
		}

		return self::outcome( true, true, $trace, $redacted ? null : $compiled->payload(), self::request( $plan, $redacted ), $redacted );
	}

	/**
	 * The masked request.
	 *
	 * @param RequestPlan $plan     Plan.
	 * @param bool        $redacted Whether the body is withheld.
	 * @return array<string, mixed>
	 */
	private static function request( RequestPlan $plan, bool $redacted ): array {
		$headers = array();
		foreach ( $plan->headers as list( $name ) ) {
			$headers[] = $name;
		}

		return array(
			'method'         => $plan->method,
			'url_masked'     => self::mask( $plan->url ),
			'header_names'   => $headers,
			'content_type'   => $plan->content_type,
			'body'           => $redacted ? null : $plan->body,
			'authentication' => $plan->authentication,
			'timeout'        => $plan->timeout_seconds,
		);
	}

	/**
	 * A URL reduced to its scheme, host and port; a path or query is shown only as present.
	 *
	 * @param string $url URL, already checked by the planner.
	 */
	public static function mask( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}

		$masked = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path   = $parts['path'] ?? '';

		return $masked . ( '' === $path || '/' === $path ? $path : '/…' ) . ( isset( $parts['query'] ) ? '?…' : '' );
	}

	/**
	 * A safe error entry.
	 *
	 * @param string $code    Stable code.
	 * @param string $pointer JSON pointer into the definition.
	 * @return array{code: string, pointer: string}
	 */
	private static function error( string $code, string $pointer ): array {
		return array(
			'code'    => $code,
			'pointer' => $pointer,
		);
	}

	/**
	 * The preview response.
	 *
	 * @param bool                 $valid    Whether the definition is valid.
	 * @param bool|null            $matched  Whether conditions matched; null when not evaluated.
	 * @param EvaluationTrace|null $trace    Trace.
	 * @param DataValue|null       $payload  Payload, unless withheld.
	 * @param array|null           $request  Masked request.
	 * @param bool                 $redacted Whether personal values were withheld.
	 * @param array                $warnings Warnings.
	 * @param array                $errors   Errors.
	 * @return array<string, mixed>
	 * @phpstan-param array<string, mixed>|null $request
	 * @phpstan-param list<array<string, string>> $warnings
	 * @phpstan-param list<array<string, string|int>> $errors
	 */
	private static function outcome(
		bool $valid,
		?bool $matched,
		?EvaluationTrace $trace = null,
		?DataValue $payload = null,
		?array $request = null,
		bool $redacted = false,
		array $warnings = array(),
		array $errors = array()
	): array {
		return array(
			'valid'           => $valid,
			'matched'         => $matched,
			// JSON text, so number literals, `{}` versus `[]` and null are exact (ADR-0019).
			'payload_json'    => null === $payload || $payload->is_missing() ? null : JsonSerializer::for_payloads()->serialize( $payload ),
			'request'         => $request,
			'redacted'        => $redacted,
			'trace'           => null === $trace ? array() : $trace->entries(),
			'trace_truncated' => null !== $trace && $trace->is_truncated(),
			'warnings'        => $warnings,
			'errors'          => $errors,
		);
	}
}
