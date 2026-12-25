<?php
/**
 * Asks a model for a flow proposal.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use Throwable;
use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AiRequests;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Integrations\Abilities\Flows\DefinitionView;

/**
 * The proposal service (ARCHITECTURE.md §21.2; ADR-0032). It never writes a flow:
 *
 * 1. Resolves the target: a new flow, the current draft (or else the active definition) of
 *    an existing flow at the lock version the caller read, or one payload field's node.
 * 2. Counts the request against the hourly limit (D96), before any model call.
 * 3. Sends the prompt (ProposalPrompt) through the gateway. A reply that does not fit the
 *    format gets one corrective retry; then the request fails.
 * 4. Cleans the candidate (CandidateCleaner), puts the current destination back, and
 *    validates it exactly like manual input (FlowLifecycle::issues()).
 * 5. Records the outcome, provider, model and token counts, never the texts.
 */
final class ProposeFlow {

	/**
	 * Proposal format version.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Corrective retries after a reply that does not fit the format (D96).
	 */
	public const MAX_RETRIES = 1;

	/**
	 * Constructor.
	 *
	 * @param FlowRepository $flows     Flows.
	 * @param FlowLifecycle  $lifecycle Validation.
	 * @param EngineCatalog  $catalog   Catalog.
	 * @param AiRequests     $requests  Request log and limit.
	 * @param ModelGateway   $gateway   Model gateway.
	 */
	public function __construct(
		private readonly FlowRepository $flows,
		private readonly FlowLifecycle $lifecycle,
		private readonly EngineCatalog $catalog,
		private readonly AiRequests $requests,
		private readonly ModelGateway $gateway
	) {
	}

	/**
	 * A proposal.
	 *
	 * @param int         $user_id      User asking.
	 * @param string      $text         Request text.
	 * @param string      $target       One of ProposalPrompt::TARGETS.
	 * @param int|null    $flow_id      Flow, for an existing draft or a field chain.
	 * @param int|null    $lock_version Lock version the caller read, for those targets.
	 * @param string|null $path         Field node pointer, for a field chain.
	 * @return array<string, mixed>
	 * @throws AiFailure When no proposal could be made. A missing or changed flow, or a storage
	 *                   failure, raises PersistenceException instead.
	 */
	public function propose( int $user_id, string $text, string $target, ?int $flow_id, ?int $lock_version, ?string $path ): array {
		$text = trim( $text );
		if ( '' === $text || ! self::fits( $text ) || ! in_array( $target, ProposalPrompt::TARGETS, true ) ) {
			AiFailure::raise( AiFailure::TARGET );
		}

		$chain    = ProposalPrompt::FIELD_CHAIN === $target;
		$current  = null;
		$segments = null;
		$node     = null;
		if ( ProposalPrompt::NEW_FLOW !== $target ) {
			$current = $this->current( $flow_id, $lock_version );
			if ( $chain ) {
				$segments = null === $path ? null : JsonPointer::segments( $path );
				$node     = null === $segments || 'payload' !== ( $segments[0] ?? null ) ? null : JsonPointer::get( $current, $segments );
				$kind     = null === $node || ValueType::OBJECT !== $node->type() ? null : $node->object_get( 'kind' );
				if ( null === $segments || null === $kind || $kind->is_missing() || ValueType::STRING !== $kind->type() ) {
					AiFailure::raise( AiFailure::TARGET );
				}
			}
		} else {
			$flow_id      = null;
			$lock_version = null;
		}

		$id = $this->requests->reserve( $user_id, $target, $flow_id );
		if ( null === $id ) {
			AiFailure::raise( AiFailure::QUOTA );
		}

		$projected = null === $current ? null : DefinitionView::project( $current );
		$node_json = null === $node ? null : self::node_json( $node );
		$catalog   = $this->catalog->to_array();
		$reply     = null;
		$read      = null;
		$tokens    = array( 0, 0 );
		$reason    = null;

		try {
			for ( $attempt = 0; $attempt <= self::MAX_RETRIES && null === $read; $attempt++ ) {
				$reply      = $this->gateway->generate( ProposalPrompt::request( $text, $target, $catalog, $projected, $path, $node_json, $reason ) );
				$tokens[0] += $reply->prompt_tokens;
				$tokens[1] += $reply->completion_tokens;
				try {
					$read = ReplyReader::read( $reply->text, $chain ? ValueType::LIST : ValueType::OBJECT );
				} catch ( MalformedReply $e ) {
					$reason = $e->getMessage();
				}
			}

			if ( null === $read ) {
				AiFailure::raise( AiFailure::OUTPUT );
			}

			$proposal = $this->proposal( $read, $current, $segments, $target, $flow_id, $lock_version, $path );
		} catch ( AiFailure $failure ) {
			$this->requests->finish( $id, $failure->getMessage(), null === $reply ? '' : $reply->provider_id, null === $reply ? '' : $reply->model_id, $tokens[0], $tokens[1] );
			throw $failure;
		} catch ( Throwable $failure ) {
			// A candidate that cannot be serialized within the configuration limits.
			$this->requests->finish( $id, AiFailure::OUTPUT, null === $reply ? '' : $reply->provider_id, null === $reply ? '' : $reply->model_id, $tokens[0], $tokens[1] );
			AiFailure::raise( AiFailure::OUTPUT );
		}

		$this->requests->finish( $id, AiRequests::OK, $reply->provider_id, $reply->model_id, $tokens[0], $tokens[1] );

		return $proposal + array(
			'provider' => array(
				'id'   => $reply->provider_id,
				'name' => $reply->provider_name,
			),
			'model'    => $reply->model_id,
		);
	}

	/**
	 * The proposal built from a reply.
	 *
	 * @param array{candidate: DataValue, assumptions: list<string>, unresolved: list<string>} $read         Reply.
	 * @param DataValue|null                                                                   $current      Current definition.
	 * @param list<string>|null                                                                $segments     Field node location.
	 * @param string                                                                           $target       Target.
	 * @param int|null                                                                         $flow_id      Flow.
	 * @param int|null                                                                         $lock_version Lock version.
	 * @param string|null                                                                      $path         Field node pointer.
	 * @return array<string, mixed>
	 */
	private function proposal( array $read, ?DataValue $current, ?array $segments, string $target, ?int $flow_id, ?int $lock_version, ?string $path ): array {
		$serializer = JsonSerializer::for_configuration();
		$chain_json = null;
		if ( null !== $segments && null !== $current ) {
			$at                       = array_merge( $segments, array( 'transforms' ) );
			list( $chain, $warnings ) = CandidateCleaner::at( $read['candidate'], $at, $current );
			$candidate                = JsonPointer::set( self::without_destination( $current ), $at, $chain );
			$chain_json               = $serializer->serialize( $chain );
			if ( null === $candidate ) {
				AiFailure::raise( AiFailure::TARGET );
			}
		} else {
			list( $candidate, $warnings ) = CandidateCleaner::definition( $read['candidate'], $current );
		}

		$merged     = DefinitionView::with_destination( $candidate, $current );
		$diff       = null === $current ? null : DefinitionDiff::between( self::without_destination( $current ), $candidate );
		$configured = DefinitionView::destination( $merged )['configured'];
		$unresolved = $read['unresolved'];
		if ( ! $configured ) {
			// The destination always stays manual, whatever the model said (ADR-0032 §4).
			array_unshift( $unresolved, __( 'Enter the destination URL, and its authentication if the receiver needs it.', 'webhook-craft' ) );
		}

		$proposal = array(
			'schema_version'         => self::SCHEMA_VERSION,
			'target'                 => $target,
			'flow_id'                => $flow_id,
			'base_lock_version'      => $lock_version,
			'candidate_json'         => $serializer->serialize( $candidate ),
			'destination_configured' => $configured,
			'assumptions'            => $read['assumptions'],
			'unresolved'             => $unresolved,
			'warnings'               => $warnings,
			'issues'                 => $this->lifecycle->issues( $serializer->serialize( $merged ) ),
			'diff'                   => $diff,
		);
		if ( null !== $chain_json ) {
			$proposal['field'] = array(
				'path'            => $path,
				'transforms_json' => $chain_json,
			);
		}

		return $proposal;
	}

	/**
	 * The current definition of a flow at the lock version the caller read: its draft, or
	 * else its active definition.
	 *
	 * @param int|null $flow_id      Flow.
	 * @param int|null $lock_version Lock version.
	 * @throws PersistenceException When the flow is missing or changed. A flow without a
	 *                              definition raises AiFailure instead.
	 */
	private function current( ?int $flow_id, ?int $lock_version ): DataValue {
		$flow = null === $flow_id ? null : $this->flows->find( $flow_id );
		if ( null === $flow ) {
			throw new PersistenceException( 'webhook_craft_flow_not_found' );
		}
		if ( $flow->lock_version !== $lock_version ) {
			throw new PersistenceException( 'webhook_craft_flow_conflict' );
		}

		$text = $flow->has_draft ? $this->flows->draft( $flow ) : null;
		if ( null === $text && null !== $flow->active_revision_id ) {
			$text = $this->flows->definition( $this->flows->active_revision( $flow ) );
		}

		$current = null === $text ? null : StrictJsonDecoder::for_configuration()->decode( $text );
		if ( null === $current || ValueType::OBJECT !== $current->type() ) {
			AiFailure::raise( AiFailure::TARGET );
		}

		return $current;
	}

	/**
	 * Whether a text is valid UTF-8 of at most MAX_REQUEST_CHARS characters. Counted without
	 * mbstring, which is optional.
	 *
	 * @param string $text Text.
	 */
	private static function fits( string $text ): bool {
		$count = preg_match_all( '/./su', $text );

		return false !== $count && $count <= ProposalPrompt::MAX_REQUEST_CHARS;
	}

	/**
	 * A field node as the model may see it.
	 *
	 * @param DataValue $node Node.
	 */
	private static function node_json( DataValue $node ): string {
		return DefinitionView::project( DataValue::object_from_entries( array( array( 'node', $node ) ) ) );
	}

	/**
	 * A definition without its destination.
	 *
	 * @param DataValue $definition Definition.
	 */
	private static function without_destination( DataValue $definition ): DataValue {
		$entries = array();
		foreach ( $definition->object_entries() as $entry ) {
			if ( DefinitionView::DESTINATION !== $entry[0] ) {
				$entries[] = $entry;
			}
		}

		return DataValue::object_from_entries( $entries );
	}
}
