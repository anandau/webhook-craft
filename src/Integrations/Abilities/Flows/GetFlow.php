<?php
/**
 * The get-flow tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities\Flows;

use Throwable;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\AgentError;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;
use WPVibes\WebhookCraft\Integrations\Abilities\Schemas;
use WPVibes\WebhookCraft\Rest\RestServices;
use WP_Error;

/**
 * `webhook-craft/get-flow`: one flow with its draft, or else its published definition, as an
 * agent may see it (DefinitionView; ADR-0030, D85): without the destination, and with text
 * that holds a URL or an email address withheld. Its issues against the current catalog are
 * codes and pointers only.
 */
final class GetFlow extends FlowAbility {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'get-flow';
	}

	/**
	 * Reading flows.
	 */
	public function group(): string {
		return AgentSettings::READ;
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Read a flow', 'webhook-craft' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Returns one Webhook Craft flow: its summary, and its draft (or else its published definition) as JSON text, with the issues the editor would show. The destination is never included, only whether one is set, its method, body format, timeout and authentication type; typed text that holds a web or email address is shown as [withheld].', 'webhook-craft' );
	}

	/**
	 * Input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		return Schemas::input( array( 'id' => self::id_schema() ), array( 'id' ) );
	}

	/**
	 * Output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return Schemas::output(
			self::summary_schema() + array(
				'definition_source' => array(
					'type' => 'string',
					'enum' => array( 'draft', 'active', 'none' ),
				),
				'definition_json'   => array( 'type' => array( 'string', 'null' ) ),
				'destination'       => array( 'type' => 'object' ),
				'issues'            => Schemas::errors(),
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
		$id = $this->target( $input );

		try {
			$flow = null === $id ? null : $services->flows->find( $id );
			if ( null === $flow ) {
				return AgentError::of( 'webhook_craft_flow_not_found', 404 );
			}

			$revision = null === $flow->active_revision_id ? null : $services->flows->active_revision( $flow );
			$draft    = $flow->has_draft ? $services->flows->draft( $flow ) : null;
			$text     = $draft ?? ( null === $revision ? null : $services->flows->definition( $revision ) );
			$issues   = null === $text ? array() : $services->lifecycle->issues( $text );
			$view     = null;
			if ( null !== $text ) {
				$definition = StrictJsonDecoder::for_configuration()->decode( $text );
				$view       = array( DefinitionView::project( $definition ), DefinitionView::destination( $definition ) );
			}
		} catch ( Throwable $failure ) {
			return AgentError::from( $failure );
		}

		return self::summary( $flow, $revision ) + array(
			'definition_source' => null === $draft ? ( null === $revision ? 'none' : 'active' ) : 'draft',
			'definition_json'   => null === $view ? null : $view[0],
			'destination'       => null === $view ? array( 'configured' => false ) : $view[1],
			'issues'            => OutputPolicy::issues( $issues ),
		);
	}
}
