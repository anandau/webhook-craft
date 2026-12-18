<?php
/**
 * A flow's credential.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Application\Execution;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Engine\Request\RequestPlanException;
use WPVibes\WebhookCraft\Infrastructure\Persistence\CredentialRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;

/**
 * The credential a definition authenticates with, checked as delivery needs it: active, of
 * the definition's type. Used by event dispatch and by test sends (D37).
 */
final class FlowCredential {

	/**
	 * The active credential the flow authenticates with, and the header names it reserves.
	 *
	 * @param CredentialRepository $credentials Credentials.
	 * @param DataValue            $definition  Definition.
	 * @return array{int|null, list<string>}
	 * @throws RequestPlanException When it is missing, revoked or of another type.
	 * @throws PersistenceException When the read fails.
	 */
	public static function resolve( CredentialRepository $credentials, DataValue $definition ): array {
		$authentication = $definition->object_get( 'destination' )->object_get( 'authentication' );
		$type           = $authentication->object_get( 'type' )->raw();
		if ( 'none' === $type ) {
			return array( null, array() );
		}

		$alias      = $authentication->object_get( 'credential' )->raw();
		$credential = is_string( $alias ) ? $credentials->find_by_uuid( $alias ) : null;
		if ( null === $credential || ! $credential->is_active() || $credential->type->value !== $type ) {
			RequestPlanException::raise( 'webhook_craft_credential_unavailable', '/destination/authentication/credential' );
		}

		return array( $credential->id, isset( $credential->public_config['header'] ) ? array( $credential->public_config['header'] ) : array() );
	}
}
