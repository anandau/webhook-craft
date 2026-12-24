<?php
/**
 * Permission, quota and audit around every agent tool.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Abilities;

use Closure;
use Throwable;
use WP_Error;
use WPVibes\WebhookCraft\Application\Settings\AgentSettings;
use WPVibes\WebhookCraft\Infrastructure\Persistence\AgentRecords;
use WPVibes\WebhookCraft\Infrastructure\Persistence\PersistenceException;
use WPVibes\WebhookCraft\Rest\RestServices;

/**
 * The permission and execute callbacks of every agent tool (docs/PHASE_6_PLAN.md D80, D81;
 * ADR-0029).
 *
 * - **permission():** the tool's switch is on, the user is logged in and has the tool's
 *   capability. It answers `true` or `false` only, and charges no quota: the REST route and
 *   the MCP Adapter check permission before `WP_Ability::execute()`, which checks again. A
 *   refusal ends the call on every channel, so each refusal writes exactly one audit row with
 *   the plugin's reason; the caller sees the channel's own refusal code.
 * - **execute():** runs at most once per call. It checks permission again, counts the call
 *   against the per-minute quota (a call over the limit returns
 *   `webhook_craft_agent_rate_limited` without doing the work), runs the tool, and writes one
 *   audit row with the outcome. If the quota or the audit cannot be written, the call is
 *   refused or its result withheld: it fails closed.
 * - Input that breaks a tool's input schema is refused by WordPress before either callback
 *   runs; such a call is not audited and uses no quota (D81 as amended).
 */
final class AbilityRunner {

	/**
	 * Constructor.
	 *
	 * @param Closure      $services Shared services: `fn (): RestServices`, built on the first call.
	 * @param AgentRecords $records  Audit and quota.
	 * @phpstan-param Closure(): RestServices $services
	 */
	public function __construct(
		private readonly Closure $services,
		private readonly AgentRecords $records
	) {
	}

	/**
	 * The permission callback.
	 *
	 * @param AbilityInterface $ability Tool.
	 * @param mixed            $input   Input, valid for the tool's input schema.
	 */
	public function permission( AbilityInterface $ability, mixed $input = null ): bool {
		$refusal = self::refusal( $ability );
		if ( null === $refusal ) {
			return true;
		}

		$this->audit( $ability, $refusal, $ability->target( is_array( $input ) ? $input : array() ) );

		return false;
	}

	/**
	 * The execute callback.
	 *
	 * @param AbilityInterface $ability Tool.
	 * @param mixed            $input   Input, valid for the tool's input schema.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( AbilityInterface $ability, mixed $input ): array|WP_Error {
		$input  = is_array( $input ) ? $input : array();
		$target = $ability->target( $input );

		// WordPress checks permission before calling this; checked again in case a switch or a
		// capability changed in between.
		$refusal = self::refusal( $ability );
		if ( null !== $refusal ) {
			$this->audit( $ability, $refusal, $target );

			return AgentError::of( $refusal, 403 );
		}

		try {
			$number = $this->records->charge( get_current_user_id() );
		} catch ( PersistenceException ) {
			$this->audit( $ability, 'webhook_craft_agent_quota_unavailable', $target );

			return AgentError::of( 'webhook_craft_agent_quota_unavailable', 503 );
		}

		if ( $number > AgentRecords::LIMIT_PER_MINUTE ) {
			$this->audit( $ability, 'webhook_craft_agent_rate_limited', $target );

			return AgentError::of( 'webhook_craft_agent_rate_limited', 429 );
		}

		try {
			$result = $ability->execute( $input, ( $this->services )() );
		} catch ( Throwable $failure ) {
			$result = AgentError::of( AgentError::code( $failure, 'webhook_craft_agent_failed' ), 500 );
		}

		try {
			$this->records->audit( get_current_user_id(), self::full_name( $ability ), $result instanceof WP_Error ? (string) $result->get_error_code() : AgentRecords::OK, $ability->target( $input, $result ) );
		} catch ( PersistenceException ) {
			return AgentError::of( 'webhook_craft_agent_audit_failed', 503 );
		}

		// The last check on every answer: no URL or email address leaves through any tool
		// (ADR-0029, ADR-0030). Tools already withhold such values themselves.
		if ( is_array( $result ) ) {
			$clean = OutputPolicy::scrub( $result );

			return is_array( $clean ) ? $clean : array();
		}

		return $result;
	}

	/**
	 * The tool's full ability name.
	 *
	 * @param AbilityInterface $ability Tool.
	 * @return lowercase-string&non-falsy-string
	 */
	public static function full_name( AbilityInterface $ability ): string {
		return AbilitiesAdapter::NAMESPACE . '/' . $ability->name();
	}

	/**
	 * Why the current user may not use a tool now, or null when they may.
	 *
	 * @param AbilityInterface $ability Tool.
	 */
	private static function refusal( AbilityInterface $ability ): ?string {
		if ( ! AgentSettings::enabled( $ability->group() ) ) {
			return 'webhook_craft_agent_disabled';
		}

		if ( ! is_user_logged_in() ) {
			return 'webhook_craft_agent_login_required';
		}

		return current_user_can( $ability->capability() ) ? null : 'webhook_craft_agent_not_authorized';
	}

	/**
	 * Audits a refusal; a refusal stands even if it cannot be recorded.
	 *
	 * @param AbilityInterface $ability Tool.
	 * @param string           $code    Reason.
	 * @param int|null         $target  Target object ID.
	 */
	private function audit( AbilityInterface $ability, string $code, ?int $target ): void {
		try {
			$this->records->audit( get_current_user_id(), self::full_name( $ability ), $code, $target );
		} catch ( PersistenceException ) {
			// The call is refused either way.
			return;
		}
	}
}
