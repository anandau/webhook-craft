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
