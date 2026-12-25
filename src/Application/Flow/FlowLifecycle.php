<?php
/**
 * Flow lifecycle.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Flow;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Catalog\EngineCatalog;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\JsonSerializer;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanner;
use WPVibes\WebhookCraft\Engine\Validation\FlowValidator;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\RevisionRecord;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;

/**
 * Draft, publish, enable and disable (ARCHITECTURE.md §11, §12, §15; ADR-0015).
 *
 * - Publishing validates the definition against the current catalog with the authoritative
 *   validator, then checks its credential reference: an existing, active credential of the
 *   authentication's type. Only a valid definition becomes a revision, stored as canonical
 *   JSON.
 * - Enabling needs a ready master key (no live activation without one, §12) and an active
 *   revision that is still valid now, because an integration or credential may have gone.
 * - Disabling and saving drafts are always allowed. Nothing here sends a request.
 */
final class FlowLifecycle {

	/**
	 * Progress of the one-time removal of drafts equal to their published revision
	 * ({@see self::drop_published_drafts()}): the last flow ID checked, or `done`.
	 */
	public const DRAFTS_CHECKED_OPTION = 'webhook_craft_drafts_checked';

	/**
	 * Constructor.
	 *
	 * @param FlowRepository       $flows       Flows.
	 * @param CredentialRepository $credentials Credentials.
	 * @param EngineCatalog        $catalog     Current catalog.
	 * @param Vault                $vault       Vault.
	 */
	public function __construct(
		private readonly FlowRepository $flows,
		private readonly CredentialRepository $credentials,
		private readonly EngineCatalog $catalog,
		private readonly Vault $vault
	) {
	}

	/**
	 * Saves a draft. A draft must be a JSON object within the configuration limits; it is
	 * not validated as a definition (the draft validator is Phase 3). A draft that is exactly
	 * the published revision is not kept: the flow then has no unpublished edits, and the
	 * flows list can count those without decrypting every draft.
	 *
	 * @param int         $flow_id       Flow ID.
	 * @param string      $draft_json    Draft JSON.
	 * @param int         $expected_lock Lock version the caller read.
	 * @param int         $user_id       Acting user.
	 * @param string|null $name          New name, saved with the draft; null keeps it.
	 * @throws FlowPublishException When it is not a JSON object.
	 */
	public function save_draft( int $flow_id, string $draft_json, int $expected_lock, int $user_id, ?string $name = null ): FlowRecord {
		$draft = self::decode( $draft_json );
		if ( ValueType::OBJECT !== $draft->type() ) {
			FlowPublishException::raise_one( 'webhook_craft_invalid_type', '' );
		}

		$text = JsonSerializer::for_configuration()->serialize( $draft );
		if ( $this->is_published_text( $flow_id, $expected_lock, $text ) ) {
			$text = null;
		}

		return $this->flows->save_draft( $flow_id, $text, $expected_lock, $user_id, $name );
	}

	/**
	 * Creates a disabled flow whose draft is the given definition, kept as canonical text
	 * like any saved draft. Nothing is published or enabled.
	 *
	 * @param string $name       Name.
	 * @param string $draft_json Draft JSON.
	 * @param int    $user_id    Acting user.
	 * @throws FlowPublishException When it is not a JSON object.
	 */
	public function create_with_draft( string $name, string $draft_json, int $user_id ): FlowRecord {
		$draft = self::decode( $draft_json );
		if ( ValueType::OBJECT !== $draft->type() ) {
			FlowPublishException::raise_one( 'webhook_craft_invalid_type', '' );
		}

		return $this->flows->create_with_draft( $name, JsonSerializer::for_configuration()->serialize( $draft ), $user_id );
	}

	/**
	 * Whether a text is exactly the flow's published revision, at the lock version the caller
	 * read. A revision that cannot be read is treated as different, so the draft is kept.
	 *
	 * @param int    $flow_id       Flow ID.
	 * @param int    $expected_lock Lock version the caller read.
	 * @param string $text          Canonical definition text.
	 */
	private function is_published_text( int $flow_id, int $expected_lock, string $text ): bool {
		try {
			$flow = $this->flows->find( $flow_id );

			return null !== $flow && null !== $flow->active_revision_id && $flow->lock_version === $expected_lock && $this->flows->definition( $this->flows->active_revision( $flow ) ) === $text;
		} catch ( PersistenceException ) {
			return false;
		}
	}

	/**
	 * Removes drafts that are exactly their published revision, once per site. Before drafts
	 * equal to the published revision were dropped on save and publish, a published flow kept
	 * its draft; the flows list would show every such flow as having unpublished edits.
	 * Runs in bounded passes: the option holds the last flow checked until every flow has
	 * been, and then `done`. A draft that cannot be read is kept, and the pass stops so it is
	 * tried again.
	 *
	 * @param int $limit Most flows checked in this call.
	 */
	public function drop_published_drafts( int $limit = 500 ): void {
		$state = get_option( self::DRAFTS_CHECKED_OPTION, '0' );
		if ( 'done' === $state ) {
			return;
		}

		$after   = is_string( $state ) && 1 === preg_match( '/^[0-9]{1,19}\z/', $state ) ? (int) $state : 0;
		$checked = 0;
		$done    = false;
		try {
			do {
				$flows = $this->flows->published_with_draft( $after, FlowRepository::FLOW_PAGE_SIZE );
				foreach ( $flows as $flow ) {
					if ( $this->is_published_draft( $flow ) ) {
						$this->flows->drop_draft( $flow->id, $flow->lock_version );
					}

					$after = $flow->id;
					++$checked;
				}
				$done = FlowRepository::FLOW_PAGE_SIZE !== count( $flows );
			} while ( ! $done && $checked < $limit );
		} catch ( \Throwable ) {
			// A read or write failed (or the vault is not ready): the flows checked so far
			// are kept as progress, and the rest is tried on a later request.
			$done = false;
		}

		update_option( self::DRAFTS_CHECKED_OPTION, $done ? 'done' : (string) $after, false );
	}

	/**
	 * Whether a flow's draft is exactly its published revision. A draft that is not valid
	 * JSON is not.
	 *
	 * @param FlowRecord $flow Published flow with a draft.
	 * @throws PersistenceException When the draft or revision cannot be read.
	 */
	private function is_published_draft( FlowRecord $flow ): bool {
		$draft = $this->flows->draft( $flow );
		if ( null === $draft ) {
			return false;
		}

		try {
			return $this->canonical( $draft ) === $this->flows->definition( $this->flows->active_revision( $flow ) );
		} catch ( FlowPublishException ) {
			return false;
		}
	}

	/**
	 * The canonical text of a definition, as a draft is saved and a revision is published.
	 *
	 * @param string $json Definition JSON.
	 * @throws FlowPublishException When it is not valid JSON within the limits.
	 */
	public function canonical( string $json ): string {
		return JsonSerializer::for_configuration()->serialize( self::decode( $json ) );
	}

	/**
	 * Issues of a draft against the current catalog, for the editor. A draft may be saved with
	 * issues; only publishing requires none (docs/UI_UX.md).
	 *
	 * @param string $draft_json Draft JSON.
	 * @return list<array{code: string, pointer: string, offset?: int}>
	 */
	public function issues( string $draft_json ): array {
		return array_map( static fn ( $error ): array => $error->to_array(), ( new FlowValidator( $this->catalog ) )->validate_json( $draft_json )->errors() );
	}

	/**
	 * Everything that would stop a draft from being published, for the editor: the structural
	 * issues first and, once there are none, the credential and endpoint checks that publishing
	 * runs. The editor then never shows a draft as ready that publishing refuses.
	 *
	 * @param string $draft_json Draft JSON.
	 * @return list<array{code: string, pointer: string, offset?: int}>
	 */
	public function publish_issues( string $draft_json ): array {
		$structural = $this->issues( $draft_json );
		if ( array() !== $structural ) {
			return $structural;
		}

		try {
			$this->assert_publishable( self::decode( $draft_json ) );
		} catch ( FlowPublishException $e ) {
			return array_map( static fn ( $error ): array => $error->to_array(), $e->result->errors() );
		}

		return array();
	}

	/**
	 * Validates and publishes a definition as the flow's active revision.
	 *
	 * @param int    $flow_id         Flow ID.
	 * @param string $definition_json Definition JSON.
	 * @param int    $expected_lock   Lock version the caller read.
	 * @param int    $user_id         Acting user.
	 * @throws PersistenceException When the vault is not ready, or the flow is missing or changed. An invalid
	 *                              definition is a FlowPublishException.
	 */
	public function publish( int $flow_id, string $definition_json, int $expected_lock, int $user_id ): RevisionRecord {
		if ( ! $this->vault->is_ready() ) {
			throw new PersistenceException( 'webhook_craft_vault_unavailable' );
		}

		$definition = self::decode( $definition_json );
		$this->assert_publishable( $definition );

		return $this->flows->publish(
			$flow_id,
			self::text( $definition->object_get( 'trigger' )->object_get( 'id' ) ),
			self::integer( $definition->object_get( 'schema_version' ) ),
			JsonSerializer::for_configuration()->serialize( $definition ),
			$expected_lock,
			$user_id
		);
	}

	/**
	 * Enables a flow whose active revision is still valid.
	 *
	 * @param int $flow_id       Flow ID.
	 * @param int $expected_lock Lock version the caller read.
	 * @param int $user_id       Acting user.
	 * @throws PersistenceException When the vault is not ready, the flow is missing, changed or
	 *                              unpublished, or its active revision belongs to another flow.
	 *                              An active revision that is no longer valid is a FlowPublishException.
	 */
	public function enable( int $flow_id, int $expected_lock, int $user_id ): FlowRecord {
		if ( ! $this->vault->is_ready() ) {
			throw new PersistenceException( 'webhook_craft_vault_unavailable' );
		}

		$flow = $this->flows->find( $flow_id );
		if ( null === $flow ) {
			throw new PersistenceException( 'webhook_craft_flow_not_found' );
		}

		// The active revision must belong to this flow; checked before anything is decrypted.
		$revision = $this->flows->active_revision( $flow );

		$this->assert_publishable( self::decode( $this->flows->definition( $revision ) ) );

		return $this->flows->set_enabled( $flow_id, true, $expected_lock, $user_id );
	}

	/**
	 * Disables a flow. Always allowed.
	 *
	 * @param int $flow_id       Flow ID.
	 * @param int $expected_lock Lock version the caller read.
	 * @param int $user_id       Acting user.
	 * @throws PersistenceException When the flow is missing or changed.
	 */
	public function disable( int $flow_id, int $expected_lock, int $user_id ): FlowRecord {
		return $this->flows->set_enabled( $flow_id, false, $expected_lock, $user_id );
	}

	/**
	 * Validates a definition and its credential reference.
	 *
	 * @param DataValue $definition Definition.
	 * @throws FlowPublishException When it is not publishable.
	 */
	private function assert_publishable( DataValue $definition ): void {
		$result = ( new FlowValidator( $this->catalog ) )->validate( $definition );
		if ( ! $result->is_valid() ) {
			FlowPublishException::raise( $result );
		}

		$authentication = $definition->object_get( 'destination' )->object_get( 'authentication' );
		$type           = self::text( $authentication->object_get( 'type' ) );
		$reserved       = array();

		if ( 'none' !== $type ) {
			$credential = $this->credentials->find_by_uuid( self::text( $authentication->object_get( 'credential' ) ) );
			if ( null === $credential || ! $credential->is_active() || $credential->type->value !== $type ) {
				FlowPublishException::raise_one( 'webhook_craft_credential_unavailable', '/destination/authentication/credential' );
			}

			if ( isset( $credential->public_config['header'] ) ) {
				$reserved[] = $credential->public_config['header'];
			}
		}

		// The endpoint and header policies, which the structural validator leaves to the
		// application (schema/flow-definition.v1.schema.json describes them as semantic).
		$violation = RequestPlanner::policy_violation( $definition, $reserved );
		if ( null !== $violation ) {
			FlowPublishException::raise_one( $violation[0], $violation[1] );
		}
	}

	/**
	 * A validated string member; empty when it is not a string.
	 *
	 * @param DataValue $value Value.
	 */
	private static function text( DataValue $value ): string {
		$raw = $value->is_missing() ? null : $value->raw();

		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * A validated integer member; 0 when it is not an integer.
	 *
	 * @param DataValue $value Value.
	 */
	private static function integer( DataValue $value ): int {
		$raw = $value->is_missing() ? null : $value->raw();

		return is_int( $raw ) ? $raw : 0;
	}

	/**
	 * Strictly decodes configuration JSON.
	 *
	 * @param string $json JSON.
	 * @throws FlowPublishException When it is not valid JSON within the limits.
	 */
	private static function decode( string $json ): DataValue {
		try {
			return StrictJsonDecoder::for_configuration()->decode( $json );
		} catch ( JsonDecodeException $e ) {
			FlowPublishException::raise_one( $e->getMessage(), '', $e->offset );
		}
	}
}
