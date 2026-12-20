/**
 * Human messages for the stable error codes the REST routes return. A code without a message
 * here is shown as the code itself, which is always safe: codes never carry a value.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { ApiError } from './api/client';
import { JsonError } from './json/strict';

function known( code: string ): string | null {
	switch ( code ) {
		case 'webhook_craft_flow_conflict':
			return __(
				'This flow was changed somewhere else since you opened it. Reload it to see the latest version; your unsaved changes here are kept until you reload.',
				'webhook-craft'
			);
		case 'webhook_craft_flow_not_found':
			return __( 'This flow no longer exists.', 'webhook-craft' );
		case 'webhook_craft_flow_not_published':
			return __(
				'Publish the flow before enabling it.',
				'webhook-craft'
			);
		case 'webhook_craft_no_draft':
			return __(
				'There is no saved draft to publish. Save the draft first.',
				'webhook-craft'
			);
		case 'webhook_craft_definition_invalid':
			return __(
				'The draft has problems that must be fixed before it can be published.',
				'webhook-craft'
			);
		case 'webhook_craft_name_invalid':
			return __(
				'Enter a name of 1 to 191 characters.',
				'webhook-craft'
			);
		case 'webhook_craft_vault_unavailable':
			return __(
				'The encryption key is not available. Check the master key on the Status screen.',
				'webhook-craft'
			);
		case 'webhook_craft_schema_not_current':
			return __(
				'The database update has not finished yet. Try again shortly.',
				'webhook-craft'
			);
		case 'webhook_craft_database_error':
		case 'webhook_craft_storage_error':
			return __(
				'The database could not be read or written. Try again.',
				'webhook-craft'
			);
		case 'webhook_craft_commit_uncertain':
			return __(
				'The database did not confirm the change. Reload to see whether it was saved.',
				'webhook-craft'
			);
		case 'webhook_craft_sample_unavailable':
			return __( 'That sample is not available.', 'webhook-craft' );
		case 'webhook_craft_sample_not_authorized':
			return __(
				'You may not use that record as a sample.',
				'webhook-craft'
			);
		case 'webhook_craft_sample_excluded_by_trigger_options':
			return __(
				"That sample does not match the trigger's options.",
				'webhook-craft'
			);
		case 'webhook_craft_conditions_not_matched':
			return __(
				'The sample does not pass the conditions, so a test would send nothing.',
				'webhook-craft'
			);
		case 'webhook_craft_delivery_not_found':
			return __( 'This delivery no longer exists.', 'webhook-craft' );
		case 'webhook_craft_delivery_in_flight':
			return __(
				'This delivery is being sent right now, so it cannot be cancelled.',
				'webhook-craft'
			);
		case 'webhook_craft_delivery_not_waiting':
			return __(
				'This delivery is no longer waiting, so there is nothing to cancel. Reload to see its state.',
				'webhook-craft'
			);
		case 'webhook_craft_delivery_not_replayable':
			return __(
				'Only a finished live delivery can be replayed.',
				'webhook-craft'
			);
		case 'webhook_craft_delivery_request_erased':
		case 'webhook_craft_request_not_found':
			return __(
				'The stored request was erased, so this delivery cannot be replayed.',
				'webhook-craft'
			);
		case 'webhook_craft_flow_disabled':
			return __(
				'The flow is disabled. Enable it before replaying its deliveries.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_unavailable':
			return __(
				'The credential this delivery used was revoked or is unreadable.',
				'webhook-craft'
			);
		case 'webhook_craft_destination_not_allowed':
			return __(
				'The destination address is no longer allowed.',
				'webhook-craft'
			);
		case 'webhook_craft_idempotency_unsupported':
			return __(
				'This request has no idempotency header, so the original key cannot be kept. Replay with a new key.',
				'webhook-craft'
			);
		case 'webhook_craft_replay_limit':
			return __(
				'This delivery has been replayed the maximum number of times.',
				'webhook-craft'
			);
		case 'webhook_craft_revision_changed':
			return __(
				'Another revision was published since you confirmed. Nothing was sent. Check the new details and confirm again.',
				'webhook-craft'
			);
		case 'webhook_craft_replay_conflict':
			return __(
				'This delivery was replayed since you opened it. Reload to see the latest replays before replaying again.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_not_found':
			return __( 'This credential no longer exists.', 'webhook-craft' );
		case 'webhook_craft_credential_revoked':
			return __(
				'This credential is revoked and cannot be changed.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_secret_invalid':
			return __(
				'A secret value was not accepted. Tokens and keys use visible ASCII characters without spaces at either end; a username cannot contain a colon; nothing may hold line breaks or exceed 4096 bytes.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_header_invalid':
		case 'webhook_craft_credential_config_invalid':
			return __(
				'Enter a valid header name (letters, digits and hyphens).',
				'webhook-craft'
			);
		case 'webhook_craft_credential_header_reserved':
			return __(
				'That header is reserved by HTTP or the plugin. Choose another name.',
				'webhook-craft'
			);
		case 'webhook_craft_waiting_choice_required':
			return __(
				'Deliveries are waiting. Choose whether to send or cancel them.',
				'webhook-craft'
			);
		case 'webhook_craft_origin_unavailable':
			return __(
				"The site's address could not be read, so it was not recorded.",
				'webhook-craft'
			);
		case 'webhook_craft_setting_not_saved':
			return __(
				'The setting could not be saved. Try again.',
				'webhook-craft'
			);
		case 'rest_cookie_invalid_nonce':
			return __(
				'Your session expired. Reload the page.',
				'webhook-craft'
			);
		case 'rest_forbidden':
			return __( 'You are not allowed to do this.', 'webhook-craft' );
		case 'webhook_craft_network_error':
			return __(
				'The site could not be reached. Check your connection and try again.',
				'webhook-craft'
			);
		case 'webhook_craft_internal_error':
			return __(
				'Something went wrong on the server. Try again.',
				'webhook-craft'
			);
		default:
			return null;
	}
}

/**
 * A message for any failure the screens show.
 *
 * @param failure What was thrown.
 */
/**
 * The human message for a stable code, or null when it has none and is shown as the code.
 *
 * @param code Code.
 */
export function codeMessage( code: string ): string | null {
	return known( code );
}

export function failureMessage( failure: unknown ): string {
	if ( failure instanceof ApiError ) {
		return (
			known( failure.code ) ??
			sprintf(
				/* translators: %s: stable error code. */
				__( 'The request failed (%s).', 'webhook-craft' ),
				failure.code
			)
		);
	}

	if ( failure instanceof JsonError ) {
		return jsonMessage( failure );
	}

	return __( 'Something went wrong. Try again.', 'webhook-craft' );
}

/**
 * A message for JSON text the editor could not accept.
 *
 * @param error The parse error.
 */
export function jsonMessage( error: JsonError ): string {
	let reason: string;
	switch ( error.code ) {
		case 'webhook_craft_json_non_integer':
			reason = __(
				'numbers must be whole numbers; write decimals as text',
				'webhook-craft'
			);
			break;
		case 'webhook_craft_json_integer_out_of_range':
			reason = __(
				'the number is too large; write it as text',
				'webhook-craft'
			);
			break;
		case 'webhook_craft_json_duplicate_key':
			reason = __( 'the same key appears twice', 'webhook-craft' );
			break;
		case 'webhook_craft_json_forbidden_key':
			reason = __( 'that key name is not allowed', 'webhook-craft' );
			break;
		default:
			reason = __( 'the JSON is not well formed', 'webhook-craft' );
	}

	return sprintf(
		/* translators: 1: reason, 2: character position. */
		__( 'Invalid JSON: %1$s (at character %2$d).', 'webhook-craft' ),
		reason,
		error.offset + 1
	);
}
