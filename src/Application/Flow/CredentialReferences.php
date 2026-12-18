<?php
/**
 * Credential references.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Flow;

use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Infrastructure\Security\VaultException;

/**
 * How many enabled flows use each credential, for the credentials list (ARCHITECTURE.md
 * §14.4; ADR-0020). A flow's credential is named only inside its encrypted definition, so
 * every enabled flow's active definition is read, in bounded pages.
 */
final class CredentialReferences {

	/**
	 * Constructor.
	 *
	 * @param FlowRepository $flows Flows.
	 */
	public function __construct( private readonly FlowRepository $flows ) {
	}

	/**
	 * Enabled flows per credential UUID; credentials no enabled flow uses are absent.
	 *
	 * @return array<string, int>
	 * @throws PersistenceException When a read fails.
	 * @throws VaultException When a definition cannot be decrypted.
	 */
	public function counts(): array {
		$counts = array();
		$after  = 0;

		do {
			$revisions = $this->flows->active_enabled( $after );
			$read      = count( $revisions );
			foreach ( $revisions as $revision ) {
				$after      = $revision->flow_id;
				$definition = json_decode( $this->flows->definition( $revision ), true );
				$credential = is_array( $definition ) ? ( $definition['destination']['authentication']['credential'] ?? null ) : null;
				if ( is_string( $credential ) ) {
					$counts[ $credential ] = ( $counts[ $credential ] ?? 0 ) + 1;
				}
			}
		} while ( FlowRepository::FLOW_PAGE_SIZE === $read );

		return $counts;
	}
}
