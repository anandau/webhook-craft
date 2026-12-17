<?php
/**
 * Flow lifecycle integration tests.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Tests\Integration;

use WPVibes\WebhookCraft\Application\Flow\FlowLifecycle;
use WPVibes\WebhookCraft\Application\Flow\FlowPublishException;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\Schema;
use WPVibes\WebhookCraft\Infrastructure\Security\MasterKeyring;
use WPVibes\WebhookCraft\Infrastructure\Security\Vault;
use WPVibes\WebhookCraft\Tests\Support\FixedClock;
use WPVibes\WebhookCraft\Tests\Support\PilotCatalog;

/**
 * Publish validates; enable needs a key and a still-valid revision (§11, §12).
 */
final class FlowLifecycleTest extends IntegrationTestCase {

	/**
	 * A basic secret.
	 *
	 * @param string $username Username.
	 * @param string $password Password.
	 * @return array<string, string>
	 */
	private static function basic( string $username, string $password ): array {
		return array(
			'username' => $username,
			'password' => $password,
		);
	}

	/**
	 * Vault.
	 *
	 * @var Vault
	 */
	private Vault $vault;

	/**
	 * Flows.
	 *
	 * @var FlowRepository
	 */
	private FlowRepository $flows;

	/**
	 * Credentials.
	 *
	 * @var CredentialRepository
	 */
	private CredentialRepository $credentials;

	protected function setUp(): void {
		parent::setUp();

		$this->vault       = self::vault();
		$this->flows       = new FlowRepository( self::wpdb(), $this->vault, new FixedClock() );
		$this->credentials = new CredentialRepository( self::wpdb(), $this->vault, new FixedClock() );
	}

	/**
	 * A lifecycle over the pilot catalog.
	 *
	 * @param PilotCatalog|null $catalog Catalog; the runtime pilot catalog when null.
	 * @param Vault|null        $vault   Vault; the test vault when null.
	 */
	private function lifecycle( ?PilotCatalog $catalog = null, ?Vault $vault = null ): FlowLifecycle {
		return new FlowLifecycle( $this->flows, $this->credentials, ( $catalog ?? PilotCatalog::runtime() )->catalog, $vault ?? $this->vault );
	}

	/**
	 * The pilot definition, optionally with a credential reference.
	 *
	 * @param string|null $credential_uuid Credential UUID for bearer authentication.
	 */
	private static function pilot( ?string $credential_uuid = null ): string {
		$definition = json_decode( PilotCatalog::fixture( 'tests/Fixtures/flows/order-pilot.v1.json' ), false );
		self::assertInstanceOf( \stdClass::class, $definition );

		if ( null !== $credential_uuid ) {
			$definition->destination->authentication = (object) array(
				'type'       => 'bearer',
				'credential' => $credential_uuid,
			);
		}

		return (string) wp_json_encode( $definition );
	}

	/**
	 * The validation codes and pointers of a rejected call.
	 *
	 * @param callable $callback Callback expected to be rejected.
	 * @return list<string>
	 */
	private static function rejection( callable $callback ): array {
		try {
			$callback();
		} catch ( FlowPublishException $e ) {
			$codes = array();
			foreach ( $e->result->errors() as $error ) {
				$codes[] = $error->code . '@' . $error->pointer;
			}

			return $codes;
		} catch ( PersistenceException $e ) {
			return array( $e->getMessage() );
		}

		return array( 'accepted' );
	}

	public function test_a_valid_definition_is_published_canonically(): void {
		$flow     = $this->flows->create( 'Pilot', 1 );
		$revision = $this->lifecycle()->publish( $flow->id, self::pilot(), 0, 1 );

		self::assertSame( 'wc.order.submitted', $revision->trigger_id );
		self::assertSame( 1, $revision->schema_version );

		$stored = $this->flows->definition( $revision );
		self::assertStringNotContainsString( "\n", $stored, 'Stored as canonical compact JSON.' );
		self::assertSame( json_decode( self::pilot(), true ), json_decode( $stored, true ) );
	}

	public function test_invalid_definitions_and_credentials_are_rejected_without_a_revision(): void {
		$flow      = $this->flows->create( 'Invalid', 1 );
		$lifecycle = $this->lifecycle();

		self::assertSame( array( 'webhook_craft_json_unexpected_end@' ), self::rejection( fn () => $lifecycle->publish( $flow->id, '{"schema_version":', 0, 1 ) ) );
		self::assertContains( 'webhook_craft_unknown_trigger@/trigger/id', self::rejection( fn () => $lifecycle->publish( $flow->id, str_replace( 'wc.order.submitted', 'wc.order.unknown', self::pilot() ), 0, 1 ) ) );
		self::assertSame( array( 'webhook_craft_credential_unavailable@/destination/authentication/credential' ), self::rejection( fn () => $lifecycle->publish( $flow->id, self::pilot( wp_generate_uuid4() ), 0, 1 ) ) );

		$basic = $this->credentials->create( 'Basic', CredentialType::BASIC, array(), self::basic( 'u', 'p' ), 1 );
		self::assertSame( array( 'webhook_craft_credential_unavailable@/destination/authentication/credential' ), self::rejection( fn () => $lifecycle->publish( $flow->id, self::pilot( $basic->uuid ), 0, 1 ) ), 'The credential type must match.' );

		self::assertSame( array(), self::column( Schema::REVISIONS, 'id' ) );
		self::assertSame( array( 'webhook_craft_vault_unavailable' ), self::rejection( fn () => $this->lifecycle( null, new Vault( new MasterKeyring( null ) ) )->publish( $flow->id, self::pilot(), 0, 1 ) ) );
	}

	public function test_enabling_needs_a_key_a_revision_and_a_still_valid_definition(): void {
		$bearer    = $this->credentials->create( 'Bearer', CredentialType::BEARER, array(), array( 'token' => 't' ), 1 );
		$flow      = $this->flows->create( 'Enable', 1 );
		$lifecycle = $this->lifecycle();

		self::assertSame( array( 'webhook_craft_flow_not_published' ), self::rejection( fn () => $lifecycle->enable( $flow->id, 0, 1 ) ) );

		$lifecycle->publish( $flow->id, self::pilot( $bearer->uuid ), 0, 1 );
		self::assertSame( array( 'webhook_craft_vault_unavailable' ), self::rejection( fn () => $this->lifecycle( null, new Vault( new MasterKeyring( null ) ) )->enable( $flow->id, 1, 1 ) ), 'No live activation without a master key.' );
		self::assertContains( 'webhook_craft_unknown_trigger@/trigger/id', self::rejection( fn () => $this->lifecycle( new PilotCatalog( true, array(), array(), null, true, false ) )->enable( $flow->id, 1, 1 ) ), 'An integration that went away blocks enabling.' );

		$enabled = $lifecycle->enable( $flow->id, 1, 1 );
		self::assertTrue( $enabled->enabled );

		$disabled = $lifecycle->disable( $flow->id, 2, 1 );
		self::assertFalse( $disabled->enabled );

		$this->credentials->revoke( $bearer->id );
		self::assertSame( array( 'webhook_craft_credential_unavailable@/destination/authentication/credential' ), self::rejection( fn () => $lifecycle->enable( $flow->id, 3, 1 ) ), 'A revoked credential blocks enabling.' );
	}

	public function test_drafts_must_be_json_objects(): void {
		$flow      = $this->flows->create( 'Draft', 1 );
		$lifecycle = $this->lifecycle();

		self::assertSame( array( 'webhook_craft_invalid_type@' ), self::rejection( fn () => $lifecycle->save_draft( $flow->id, '[1]', 0, 1 ) ) );

		$saved = $lifecycle->save_draft( $flow->id, '{ "name" : "partial" }', 0, 1 );
		self::assertSame( '{"name":"partial"}', $this->flows->draft( $saved ) );
	}

	public function test_a_revision_of_another_flow_is_never_enabled(): void {
		$bearer    = $this->credentials->create( 'Bearer', CredentialType::BEARER, array(), array( 'token' => 't' ), 1 );
		$lifecycle = $this->lifecycle();
		$victim    = $this->flows->create( 'A', 1 );
		$owner     = $this->flows->create( 'B', 1 );
		$revision  = $lifecycle->publish( $owner->id, self::pilot( $bearer->uuid ), 0, 1 );

		// A's pointer names B's valid revision.
		self::wpdb()->update( self::wpdb()->prefix . Schema::FLOWS, array( 'active_revision_id' => $revision->id ), array( 'id' => $victim->id ) );

		self::assertSame( array( 'webhook_craft_revision_mismatch' ), self::rejection( fn () => $lifecycle->enable( $victim->id, 0, 1 ) ) );
		self::assertSame( '0', self::value( Schema::FLOWS, 'enabled', $victim->id ) );
		self::assertSame( '0', self::value( Schema::FLOWS, 'lock_version', $victim->id ), 'Nothing changed.' );
	}
}
