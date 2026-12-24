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
	 * not validated as a definition (the draft validator is Phase 3).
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

		return $this->flows->save_draft( $flow_id, JsonSerializer::for_configuration()->serialize( $draft ), $expected_lock, $user_id, $name );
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
