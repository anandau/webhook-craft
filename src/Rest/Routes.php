<?php
/**
 * REST route registration.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Rest;

use Closure;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WebhookCraft\Admin\Capabilities;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Application\Settings\DataSettings;
use WPVibes\WebhookCraft\Application\Settings\SendControl;
use WPVibes\WebhookCraft\Domain\Credential\CredentialType;
use WPVibes\WebhookCraft\Domain\Flow\FlowSchema;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRecord;
use WPVibes\WebhookCraft\Infrastructure\Persistence\DeliveryRepository;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AiRequests;
use WPVibes\WebhookCraft\Infrastructure\Persistence\FlowRepository;
use WPVibes\WebhookCraft\Infrastructure\System\SystemClock;
use WPVibes\WebhookCraft\Integrations\Ai\AiAvailability;
use WPVibes\WebhookCraft\Integrations\Ai\ProposalPrompt;
use WPVibes\WebhookCraft\Integrations\Ai\ProposeFlow;
use WPVibes\WebhookCraft\Integrations\Ai\WpAiClientGateway;

/**
 * Registers `webhook-craft/v1` (ARCHITECTURE.md §13; ADR-0019).
 *
 * - Every route has a permission callback on a plugin capability; WordPress answers 401 to a
 *   request without a valid login and nonce and 403 to one without the capability. A nonce
 *   is never treated as authorization.
 * - Arguments are checked by schema and again by the domain services.
 * - Services are built only for a request that reaches a callback. While the schema is not
 *   current they are unavailable and every route answers 503.
 * - Every failure becomes a safe error (RestResponse).
 */
final class Routes {

	public const NAMESPACE = 'webhook-craft/v1';

	/**
	 * Constructor.
	 *
	 * @param Closure      $factory      Builds the services, or returns null while unavailable.
	 * @param string       $prefix       Route namespace; tests register the same routes under their own.
	 * @param Closure|null $assistant    Builds the AI proposal service from the services; null for the WordPress AI Client.
	 * @param Closure|null $availability The AI assistant's state; null for AiAvailability::state().
	 * @phpstan-param Closure(): ?RestServices $factory
	 * @phpstan-param non-falsy-string $prefix
	 * @phpstan-param (Closure(RestServices): ProposeFlow)|null $assistant
	 * @phpstan-param (Closure(): string)|null $availability
	 */
	public function __construct(
		private readonly Closure $factory,
		private readonly string $prefix = self::NAMESPACE,
		private readonly ?Closure $assistant = null,
		private readonly ?Closure $availability = null
	) {
	}

	/**
	 * Hooks registration.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function routes(): void {
		$manage = self::permission( Capabilities::MANAGE_FLOWS );
		$id     = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$paging = array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => FlowRepository::MAX_PAGE_SIZE,
				'default' => 20,
			),
		);
		$lock   = array(
			'lock_version' => array(
				'type'     => 'integer',
				'minimum'  => 0,
				'required' => true,
			),
		);

		register_rest_route(
			$this->prefix,
			'/catalog',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services ): WP_REST_Response => ( new CatalogController( $services ) )->get() ),
			)
		);

		register_rest_route(
			$this->prefix,
			'/flows',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $manage,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->index( $request ) ),
					'args'                => array_merge(
						$paging,
						array(
							'search'  => array(
								'type'      => 'string',
								'maxLength' => 191,
							),
							'enabled' => array( 'type' => 'boolean' ),
							'view'    => array(
								'type' => 'string',
								'enum' => FlowRepository::VIEWS,
							),
							'trigger' => array(
								'type'      => 'string',
								'maxLength' => 100,
							),
							'orderby' => array(
								'type'    => 'string',
								'enum'    => array( 'updated', 'name' ),
								'default' => 'updated',
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $manage,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->create( $request ) ),
					'args'                => array(
						'name'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 191,
							'required'  => true,
						),
						'definition' => array(
							'type'      => 'string',
							'maxLength' => FlowSchema::MAX_CONFIG_BYTES,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/flows/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $manage,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->show( $request ) ),
					'args'                => $id,
				),
				array(
					'methods'             => 'PATCH',
					'permission_callback' => $manage,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->update( $request ) ),
					'args'                => array_merge(
						$id,
						$lock,
						array(
							'name'       => array(
								'type'      => 'string',
								'minLength' => 1,
								'maxLength' => 191,
							),
							'definition' => array(
								'type'      => 'string',
								'maxLength' => FlowSchema::MAX_CONFIG_BYTES,
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'permission_callback' => $manage,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->delete( $request ) ),
					'args'                => array_merge( $id, $lock ),
				),
			)
		);

		foreach ( array( 'publish', 'enable', 'disable', 'discard' ) as $action ) {
			register_rest_route(
				$this->prefix,
				'/flows/(?P<id>[\d]+)/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $manage,
					'callback'            => $this->handler(
						static function ( RestServices $services, WP_REST_Request $request ) use ( $action ): WP_REST_Response|WP_Error {
							$controller = new FlowsController( $services );

							return match ( $action ) {
								'publish' => $controller->publish( $request ),
								'enable'  => $controller->enable( $request ),
								'discard' => $controller->discard( $request ),
								default   => $controller->disable( $request ),
							};
						}
					),
					'args'                => array_merge( $id, $lock ),
				)
			);
		}

		register_rest_route(
			$this->prefix,
			'/flows/(?P<id>[\d]+)/duplicate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->duplicate( $request ) ),
				'args'                => $id,
			)
		);

		register_rest_route(
			$this->prefix,
			'/flows/(?P<id>[\d]+)/revisions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->revisions( $request ) ),
				'args'                => array_merge( $id, $paging ),
			)
		);

		register_rest_route(
			$this->prefix,
			'/flows/(?P<id>[\d]+)/revisions/(?P<revision>[\d]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new FlowsController( $services ) )->revision_detail( $request ) ),
				'args'                => array_merge(
					$id,
					array(
						'revision' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					)
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/samples',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new PreviewController( $services ) )->samples( $request ) ),
				'args'                => array(
					'trigger'   => array(
						'type'      => 'string',
						'maxLength' => 100,
						'required'  => true,
					),
					'search'    => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'post_type' => array(
						'type'      => 'string',
						'maxLength' => 20,
					),
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $manage,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new PreviewController( $services ) )->preview( $request ) ),
				'args'                => array(
					'definition'   => array(
						'type'      => 'string',
						'maxLength' => FlowSchema::MAX_CONFIG_BYTES,
					),
					'flow_id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'lock_version' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'sample'       => array(
						'type'                 => 'object',
						'required'             => true,
						'additionalProperties' => false,
						'properties'           => array(
							'synthetic' => array(
								'type'      => 'string',
								'maxLength' => 100,
							),
							'type'      => array(
								'type' => 'string',
								'enum' => array( 'post', 'order', 'user', 'comment' ),
							),
							'id'        => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
					'reveal'       => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		$this->operations( $id, $paging );
		$this->deliveries( $id, $paging );
		$this->assistant();
	}

	/**
	 * Registers the AI proposal route (ADR-0032 §5). Only administrators hold both
	 * capabilities by default (D94).
	 */
	private function assistant(): void {
		$flows        = self::permission( Capabilities::MANAGE_FLOWS );
		$settings     = self::permission( Capabilities::MANAGE_SETTINGS );
		$availability = $this->availability ?? static fn (): string => AiAvailability::state();
		$assistant    = $this->assistant ?? static function ( RestServices $services ): ProposeFlow {
			global $wpdb;

			return new ProposeFlow( $services->flows, $services->lifecycle, $services->catalog, new AiRequests( $wpdb, new SystemClock() ), new WpAiClientGateway() );
		};

		register_rest_route(
			$this->prefix,
			'/ai/proposals',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => static fn (): bool => $flows() && $settings(),
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new AssistantController( $availability, static fn (): ProposeFlow => $assistant( $services ) ) )->propose( $request ) ),
				'args'                => array(
					'text'         => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => ProposalPrompt::MAX_REQUEST_CHARS,
						'required'  => true,
					),
					'target'       => array(
						'type'     => 'string',
						'enum'     => ProposalPrompt::TARGETS,
						'required' => true,
					),
					'flow_id'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'lock_version' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'path'         => array(
						'type'      => 'string',
						'maxLength' => 1024,
					),
				),
			)
		);
	}

	/**
	 * Registers the credentials, settings and health routes (ADR-0020).
	 *
	 * @param array<string, array<string, mixed>> $id     The `id` argument.
	 * @param array<string, array<string, mixed>> $paging The `page` and `per_page` arguments.
	 */
	private function operations( array $id, array $paging ): void {
		$credentials = self::permission( Capabilities::MANAGE_CREDENTIALS );
		$settings    = self::permission( Capabilities::MANAGE_SETTINGS );
		$secret      = array(
			'type'                 => 'object',
			'required'             => true,
			'maxProperties'        => 2,
			'additionalProperties' => array(
				'type'      => 'string',
				'maxLength' => 4096,
			),
		);

		register_rest_route(
			$this->prefix,
			'/credentials',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $credentials,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new CredentialsController( $services ) )->index( $request ) ),
					'args'                => array_merge(
						$paging,
						array(
							'status' => array(
								'type'    => 'string',
								'enum'    => array( 'active', 'revoked', 'all' ),
								'default' => 'active',
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $credentials,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new CredentialsController( $services ) )->create( $request ) ),
					'args'                => array(
						'name'          => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 191,
							'required'  => true,
						),
						'type'          => array(
							'type'     => 'string',
							'enum'     => array_map( static fn ( CredentialType $type ): string => $type->value, CredentialType::cases() ),
							'required' => true,
						),
						'public_config' => array(
							'type'                 => 'object',
							'maxProperties'        => 1,
							'additionalProperties' => array(
								'type'      => 'string',
								'maxLength' => 100,
							),
						),
						'secret'        => $secret,
					),
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/credentials/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => 'PATCH',
					'permission_callback' => $credentials,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new CredentialsController( $services ) )->rotate( $request ) ),
					'args'                => array_merge( $id, array( 'secret' => $secret ) ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'permission_callback' => $credentials,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new CredentialsController( $services ) )->revoke( $request ) ),
					'args'                => $id,
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $settings,
					'callback'            => $this->handler( static fn ( RestServices $services ): WP_REST_Response => ( new SettingsController( $services ) )->get() ),
				),
				array(
					'methods'             => 'PATCH',
					'permission_callback' => $settings,
					'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ): WP_REST_Response => ( new SettingsController( $services ) )->update( $request ) ),
					'args'                => array(
						'paused'                   => array( 'type' => 'boolean' ),
						'acknowledge_resume'       => array( 'type' => 'boolean' ),
						'record_origin'            => array( 'type' => 'boolean' ),
						'retention_days'           => array(
							'type'    => 'integer',
							'minimum' => DataSettings::MIN_RETENTION_DAYS,
							'maximum' => DataSettings::MAX_RETENTION_DAYS,
						),
						'delete_data_on_uninstall' => array( 'type' => 'boolean' ),
						'ai_assistant'             => array( 'type' => 'boolean' ),
						'agent_access'             => array(
							'type'                 => 'object',
							'properties'           => array_fill_keys( AgentSettings::SWITCHES, array( 'type' => 'boolean' ) ),
							'additionalProperties' => false,
						),
						'waiting'                  => array(
							'type' => 'string',
							'enum' => array( SendControl::SEND, SendControl::CANCEL ),
						),
					),
				),
			)
		);

		// Health answers while the schema is not current, so it does not go through handler().
		register_rest_route(
			$this->prefix,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $settings,
				'callback'            => function (): WP_REST_Response|WP_Error {
					try {
						return ( new HealthController( ( $this->factory )() ) )->get();
					} catch ( Throwable $e ) {
						return RestResponse::from( $e );
					}
				},
			)
		);

		// The same facts with the software versions, as a file to save and share (§14.4).
		register_rest_route(
			$this->prefix,
			'/diagnostics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $settings,
				'callback'            => function (): WP_REST_Response|WP_Error {
					try {
						return ( new HealthController( ( $this->factory )() ) )->diagnostics( defined( 'WEBHOOK_CRAFT_VERSION' ) ? (string) constant( 'WEBHOOK_CRAFT_VERSION' ) : '' );
					} catch ( Throwable $e ) {
						return RestResponse::from( $e );
					}
				},
			)
		);
	}

	/**
	 * Registers the delivery routes: history, cancel, replay and test sends (ADR-0021).
	 *
	 * @param array<string, array<string, mixed>> $id     The ID argument.
	 * @param array<string, array<string, mixed>> $paging Paging arguments.
	 */
	private function deliveries( array $id, array $paging ): void {
		$logs    = self::permission( Capabilities::VIEW_LOGS );
		$replay  = self::permission( Capabilities::REPLAY );
		$confirm = array(
			'confirm' => array(
				'type'     => 'boolean',
				'required' => true,
			),
		);

		register_rest_route(
			$this->prefix,
			'/deliveries',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $logs,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->index( $request ) ),
				'args'                => array_merge(
					$paging,
					array(
						'flow_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'status'  => array(
							'type' => 'string',
							'enum' => array( DeliveryRecord::QUEUED, DeliveryRecord::RETRY_WAIT, DeliveryRecord::SENDING, DeliveryRecord::DELIVERED, DeliveryRecord::FAILED, DeliveryRecord::UNKNOWN, DeliveryRecord::BLOCKED, DeliveryRecord::CANCELLED, DeliveryRecord::PREPARATION_FAILED ),
						),
						'kind'    => array(
							'type'    => 'string',
							'enum'    => array( 'all', 'live', 'test' ),
							'default' => 'all',
						),
					)
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/deliveries/(?P<id>[\d]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $logs,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->show( $request ) ),
				'args'                => $id,
			)
		);

		register_rest_route(
			$this->prefix,
			'/deliveries/(?P<id>[\d]+)/reveal',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				// Both: seeing the delivery, and seeing its sensitive values (§13).
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::VIEW_LOGS ) && current_user_can( Capabilities::VIEW_SENSITIVE ),
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->reveal( $request ) ),
				'args'                => array_merge( $id, $confirm ),
			)
		);

		register_rest_route(
			$this->prefix,
			'/deliveries/(?P<id>[\d]+)/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $replay,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->cancel( $request ) ),
				'args'                => array_merge( $id, $confirm ),
			)
		);

		register_rest_route(
			$this->prefix,
			'/deliveries/(?P<id>[\d]+)/replay',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $replay,
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->replay( $request ) ),
				'args'                => array_merge(
					$id,
					$confirm,
					array(
						'mode'             => array(
							'type' => 'string',
							'enum' => array( DeliveryRepository::REPLAY_PRESERVE, DeliveryRepository::REPLAY_NEW ),
						),
						// The replay count the administrator saw in the detail (D41).
						'expected_replays' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => DeliveryRepository::MAX_REPLAYS,
							'required' => true,
						),
					)
				),
			)
		);

		register_rest_route(
			$this->prefix,
			'/test-deliveries',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::SEND_TESTS ) && current_user_can( Capabilities::MANAGE_FLOWS ),
				'callback'            => $this->handler( static fn ( RestServices $services, WP_REST_Request $request ) => ( new DeliveriesController( $services ) )->test( $request ) ),
				'args'                => array_merge(
					$confirm,
					array(
						'flow_id'     => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						// The published revision the administrator confirmed; another one is a 409.
						'revision_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'sample'      => array(
							'type' => 'object',
						),
					)
				),
			)
		);
	}

	/**
	 * A permission callback on one capability.
	 *
	 * @param string $capability Capability.
	 */
	private static function permission( string $capability ): Closure {
		return static fn (): bool => current_user_can( $capability );
	}

	/**
	 * A route callback that gets the services and turns every failure into a safe error.
	 *
	 * @param Closure $callback `fn (RestServices, WP_REST_Request): WP_REST_Response|WP_Error`.
	 */
	private function handler( Closure $callback ): Closure {
		return function ( WP_REST_Request $request ) use ( $callback ): WP_REST_Response|WP_Error {
			try {
				// Built for each request, never kept: the schema or key may change between
				// requests handled by one process.
				$services = ( $this->factory )();
				if ( null === $services ) {
					return RestResponse::error( 'webhook_craft_schema_not_current', 503 );
				}

				$response = $callback( $services, $request );

				return $response instanceof WP_REST_Response || $response instanceof WP_Error ? $response : RestResponse::error( 'webhook_craft_internal_error', 500 );
			} catch ( Throwable $e ) {
				return RestResponse::from( $e );
			}
		};
	}
}
