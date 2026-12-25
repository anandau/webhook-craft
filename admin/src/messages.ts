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
		case 'webhook_craft_ai_unavailable':
			return __(
				'The AI assistant is not available. An administrator can check it under Status › AI assistant.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_blocked':
			return __(
				'This site does not allow AI requests right now.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_timeout':
			return __(
				'The AI provider did not answer in time. Try again.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_provider_error':
			return __(
				'The AI provider could not answer. Try again later, or check the provider under Settings › Connectors.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_quota_reached':
			return __(
				'You have asked the AI assistant 10 times in the last hour. Try again later.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_output_invalid':
			return __(
				'The AI provider’s answer could not be used. Try again, or describe what you want differently.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_target_invalid':
			return __(
				'The AI assistant cannot work on this. Save the flow and try again.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_destination_ignored':
			return __(
				'A destination from the proposal was left out. You enter the destination yourself.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_address_removed':
			return __(
				'A web address or email address was removed from the proposal.',
				'webhook-craft'
			);
		case 'webhook_craft_ai_withheld_removed':
			return __(
				'A hidden value was removed from the proposal; enter it yourself if it is needed.',
				'webhook-craft'
			);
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
		case 'webhook_craft_never_published':
			return __(
				'This flow was never published, so there is no live version to go back to.',
				'webhook-craft'
			);
		case 'webhook_craft_nothing_to_discard':
			return __(
				'There are no unpublished edits to discard.',
				'webhook-craft'
			);
		case 'webhook_craft_revision_not_found':
			return __(
				'This revision does not belong to this flow.',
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
				'The credential is revoked, missing or of another type. Choose an active credential on the Destination tab.',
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
		case 'webhook_craft_credential_name_taken':
			return __(
				'An active credential already has this name. Choose another name, so the two cannot be mixed up.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_busy':
			return __(
				'Another credential is being added at this moment. Try again in a few seconds.',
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
		case 'webhook_craft_unsupported_schema_version':
			return __(
				'This flow was made by a newer version of the plugin. Update the plugin to edit it.',
				'webhook-craft'
			);
		case 'webhook_craft_unknown_trigger':
			return __( 'Choose a trigger.', 'webhook-craft' );
		case 'webhook_craft_trigger_unavailable':
			return __(
				'This trigger is not available on this site, for example because its plugin is inactive.',
				'webhook-craft'
			);
		case 'webhook_craft_required_member':
			return __( 'A required setting is missing.', 'webhook-craft' );
		case 'webhook_craft_unknown_member':
			return __(
				'This setting is not recognised. Remove it in the JSON view.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_type':
			return __( 'This value has the wrong type here.', 'webhook-craft' );
		case 'webhook_craft_invalid_value':
			return __( 'This value is not allowed here.', 'webhook-craft' );
		case 'webhook_craft_out_of_range':
			return __(
				'This number is outside the allowed range.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_identifier':
			return __(
				'This name may only use lowercase letters, digits, dots and underscores.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_key':
			return __(
				'Enter a key: 1 to 191 characters, without line breaks.',
				'webhook-craft'
			);
		case 'webhook_craft_duplicate_key':
			return __(
				'Two entries use the same key. Give each one its own key.',
				'webhook-craft'
			);
		case 'webhook_craft_reserved_key':
			return __(
				'That key name is reserved. Choose another.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_reference':
			return __( 'Choose a field.', 'webhook-craft' );
		case 'webhook_craft_unknown_field':
			return __(
				'This field does not exist. Choose another field.',
				'webhook-craft'
			);
		case 'webhook_craft_field_not_available_for_trigger':
			return __(
				'This field is not available for the chosen trigger. Choose another field or trigger.',
				'webhook-craft'
			);
		case 'webhook_craft_reference_out_of_scope':
			return __(
				'This field can only be used inside a list item. Use it inside “List built from each item”.',
				'webhook-craft'
			);
		case 'webhook_craft_unknown_item_field':
			return __(
				'This item field does not exist. Choose another.',
				'webhook-craft'
			);
		case 'webhook_craft_item_not_object':
			return __(
				'The items of this list are not objects, so they have no fields.',
				'webhook-craft'
			);
		case 'webhook_craft_item_schema_unknown':
			return __(
				"The fields of this list's items are not known, so they cannot be chosen.",
				'webhook-craft'
			);
		case 'webhook_craft_item_type_unknown':
			return __(
				"The type of this list's items is not known.",
				'webhook-craft'
			);
		case 'webhook_craft_collection_source_not_list':
			return __(
				'The source must be a list. Choose a field that holds a list.',
				'webhook-craft'
			);
		case 'webhook_craft_collection_node_in_condition':
			return __(
				'Lists built from items cannot be used in conditions.',
				'webhook-craft'
			);
		case 'webhook_craft_template_reference_not_scalar':
			return __(
				'Text with fields can only insert text, numbers or true/false, not lists or objects.',
				'webhook-craft'
			);
		case 'webhook_craft_template_too_long':
			return __( 'This text is too long.', 'webhook-craft' );
		case 'webhook_craft_invalid_template':
			return __(
				'This text has a field marker that is not closed or not valid. Write fields as {{field.id}}.',
				'webhook-craft'
			);
		case 'webhook_craft_template_unclosed_token':
			return __( 'A {{ is not closed with }}.', 'webhook-craft' );
		case 'webhook_craft_template_invalid_reference':
			return __(
				'A field inside {{ }} does not exist.',
				'webhook-craft'
			);
		case 'webhook_craft_node_too_deep':
			return __( 'The payload is nested too deeply.', 'webhook-craft' );
		case 'webhook_craft_too_many_nodes':
			return __( 'The payload has too many parts.', 'webhook-craft' );
		case 'webhook_craft_too_many_entries':
			return __( 'Too many entries.', 'webhook-craft' );
		case 'webhook_craft_too_many_items':
			return __( 'Too many items.', 'webhook-craft' );
		case 'webhook_craft_too_many_transforms':
			return __( 'Too many transformers on one value.', 'webhook-craft' );
		case 'webhook_craft_too_many_options':
			return __( 'Too many options.', 'webhook-craft' );
		case 'webhook_craft_too_many_headers':
			return __( 'Too many headers.', 'webhook-craft' );
		case 'webhook_craft_too_many_query_parameters':
			return __( 'Too many query parameters.', 'webhook-craft' );
		case 'webhook_craft_too_many_condition_rules':
			return __( 'Too many condition rules.', 'webhook-craft' );
		case 'webhook_craft_too_many_condition_children':
			return __( 'Too many rules in one group.', 'webhook-craft' );
		case 'webhook_craft_condition_too_deep':
			return __(
				'The condition groups are nested too deeply.',
				'webhook-craft'
			);
		case 'webhook_craft_empty_condition_group':
			return __(
				'A condition group has no rules. Add a rule or remove the group.',
				'webhook-craft'
			);
		case 'webhook_craft_empty_group':
			return __(
				'A condition group has no rules. Add a rule or remove the group.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_condition_kind':
			return __( 'This condition is not valid.', 'webhook-craft' );
		case 'webhook_craft_invalid_condition':
			return __( 'This condition is not valid.', 'webhook-craft' );
		case 'webhook_craft_unknown_operator':
			return __( 'This comparison is not known.', 'webhook-craft' );
		case 'webhook_craft_operator_requires_right':
			return __(
				'This comparison needs a value to compare with.',
				'webhook-craft'
			);
		case 'webhook_craft_operator_takes_no_right':
			return __(
				'This comparison does not take a value to compare with. Remove it.',
				'webhook-craft'
			);
		case 'webhook_craft_operand_type_mismatch':
			return __(
				'The two sides of this comparison have types that cannot be compared.',
				'webhook-craft'
			);
		case 'webhook_craft_operands_incompatible':
			return __(
				'The two sides of this comparison cannot be compared. Convert one side with a transformer.',
				'webhook-craft'
			);
		case 'webhook_craft_unknown_transformer':
			return __( 'This transformer is not available.', 'webhook-craft' );
		case 'webhook_craft_invalid_transform_options':
			return __(
				'A transformer option is missing or not valid.',
				'webhook-craft'
			);
		case 'webhook_craft_transform_type_mismatch':
			return __(
				'This transformer cannot take the value it receives. Check the type it expects.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_option_key':
			return __( 'This option is not recognised.', 'webhook-craft' );
		case 'webhook_craft_default_value_without_default_policy':
			return __(
				'A default value is set but “When the value is missing” is not “Use a default value”.',
				'webhook-craft'
			);
		case 'webhook_craft_omit_outside_object_entry':
			return __(
				'“Leave the key out” only works for a key of an object.',
				'webhook-craft'
			);
		case 'webhook_craft_json_number_not_allowed':
			return __(
				'Write this number as a whole number, or as text to keep decimals exact.',
				'webhook-craft'
			);
		case 'webhook_craft_json_too_large':
			return __( 'This value is too large.', 'webhook-craft' );
		case 'webhook_craft_config_too_large':
			return __( 'The flow is too large to save.', 'webhook-craft' );
		case 'webhook_craft_too_many_errors':
			return __(
				'There are more problems than can be listed. Fix these first.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_url':
			return __(
				'Enter a full web address that starts with https://.',
				'webhook-craft'
			);
		case 'webhook_craft_url_not_https':
			return __(
				'The address must start with https://. Plain http is not allowed.',
				'webhook-craft'
			);
		case 'webhook_craft_url_host_not_public':
			return __(
				'This address points to this computer or a private network. Use a public internet address.',
				'webhook-craft'
			);
		case 'webhook_craft_url_port_not_allowed':
			return __(
				'Only the standard HTTPS port (443) or 8080 is allowed.',
				'webhook-craft'
			);
		case 'webhook_craft_url_userinfo':
			return __(
				'Do not put a username or password in the address. Use a credential instead.',
				'webhook-craft'
			);
		case 'webhook_craft_url_fragment':
			return __(
				'Remove the # part from the address; it is never sent.',
				'webhook-craft'
			);
		case 'webhook_craft_url_too_long':
			return __( 'This address is too long.', 'webhook-craft' );
		case 'webhook_craft_invalid_header_name':
			return __(
				'Header names may only use letters, digits and hyphens.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_header_value':
			return __(
				'Header values cannot contain line breaks or control characters.',
				'webhook-craft'
			);
		case 'webhook_craft_header_reserved':
			return __(
				'This header is set by the plugin or by HTTP. Remove it, or use another name.',
				'webhook-craft'
			);
		case 'webhook_craft_header_duplicate':
			return __( 'Two headers have the same name.', 'webhook-craft' );
		case 'webhook_craft_invalid_query_key':
			return __( 'Enter a query parameter name.', 'webhook-craft' );
		case 'webhook_craft_query_key_ambiguous':
			return __(
				'Two query parameters have the same name.',
				'webhook-craft'
			);
		case 'webhook_craft_query_value_not_scalar':
			return __(
				'A query parameter value must be text, a number or true/false.',
				'webhook-craft'
			);
		case 'webhook_craft_get_with_body':
			return __(
				'A GET request cannot have a body. Set the body format to “none”, or use POST.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_body_format':
			return __( 'Choose a body format.', 'webhook-craft' );
		case 'webhook_craft_form_body_not_flat':
			return __(
				'A form body can only hold simple values, not lists or objects. Use JSON instead.',
				'webhook-craft'
			);
		case 'webhook_craft_text_body_not_string':
			return __(
				'A plain-text body must be a single text value.',
				'webhook-craft'
			);
		case 'webhook_craft_body_too_large':
			return __( 'The request body is too large.', 'webhook-craft' );
		case 'webhook_craft_body_not_encodable':
			return __(
				'The payload could not be turned into a request body.',
				'webhook-craft'
			);
		case 'webhook_craft_content_type_not_allowed':
			return __( 'That content type is not allowed.', 'webhook-craft' );
		case 'webhook_craft_invalid_credential_reference':
			return __( 'Choose a credential.', 'webhook-craft' );
		case 'webhook_craft_credential_mismatch':
			return __(
				"The credential's type does not match the authentication type.",
				'webhook-craft'
			);
		case 'webhook_craft_value_missing':
			return __(
				'A field had no value for this event, and the flow is set to stop when a value is missing.',
				'webhook-craft'
			);
		case 'webhook_craft_template_reference_null':
			return __(
				'A field inside the text was empty for this event.',
				'webhook-craft'
			);
		case 'webhook_craft_value_not_mapped':
			return __(
				'The value is not in the “Map values” list and there is no fallback.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_phone':
			return __(
				'This is not a valid phone number for the chosen country.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_region':
			return __(
				'Enter a two-letter country code, such as US or IN.',
				'webhook-craft'
			);
		case 'webhook_craft_phone_unavailable':
			return __(
				'Phone formatting is not available on this server.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_decimal':
			return __( 'This value is not a decimal number.', 'webhook-craft' );
		case 'webhook_craft_invalid_integer':
			return __( 'This value is not a whole number.', 'webhook-craft' );
		case 'webhook_craft_invalid_boolean':
			return __(
				'This value cannot be read as true or false.',
				'webhook-craft'
			);
		case 'webhook_craft_invalid_timezone':
			return __( 'This time zone is not known.', 'webhook-craft' );
		case 'webhook_craft_invalid_datetime':
			return __( 'This is not a valid date and time.', 'webhook-craft' );
		case 'webhook_craft_date_out_of_range':
			return __( 'This date is out of range.', 'webhook-craft' );
		case 'webhook_craft_division_by_zero':
			return __( 'The calculation divides by zero.', 'webhook-craft' );
		case 'webhook_craft_integer_overflow':
			return __( 'The number is too large.', 'webhook-craft' );
		case 'webhook_craft_number_overflow':
			return __( 'The number is too large.', 'webhook-craft' );
		case 'webhook_craft_inexact_amount':
			return __(
				'The amount cannot be shown exactly with that many decimals.',
				'webhook-craft'
			);
		case 'webhook_craft_unknown_currency':
			return __( 'This currency is not known.', 'webhook-craft' );
		case 'webhook_craft_duplicate_mapping':
			return __( 'Two rows map the same value.', 'webhook-craft' );
		case 'webhook_craft_invalid_utf8':
			return __(
				'The text contains characters that are not valid.',
				'webhook-craft'
			);
		case 'webhook_craft_value_too_large':
			return __( 'The value is too large.', 'webhook-craft' );
		case 'webhook_craft_list_too_large':
			return __( 'The list is too large.', 'webhook-craft' );
		case 'webhook_craft_collection_too_large':
			return __( 'The list is too large to process.', 'webhook-craft' );
		case 'webhook_craft_collection_item_not_number':
			return __(
				'Every item of the list must be a number.',
				'webhook-craft'
			);
		case 'webhook_craft_collection_item_not_scalar':
			return __(
				'Every item of the list must be text, a number or true/false.',
				'webhook-craft'
			);
		case 'webhook_craft_transform_failed':
			return __(
				'A transformer could not process the value.',
				'webhook-craft'
			);
		case 'webhook_craft_transform_output_invalid':
			return __(
				'A transformer produced a value that is not valid.',
				'webhook-craft'
			);
		case 'webhook_craft_operator_failed':
			return __( 'A comparison could not be made.', 'webhook-craft' );
		case 'webhook_craft_provider_unavailable':
			return __(
				'The data for this field could not be read on this site.',
				'webhook-craft'
			);
		case 'webhook_craft_provider_failed':
			return __(
				'The data for this field could not be read.',
				'webhook-craft'
			);
		case 'webhook_craft_operation_budget_exceeded':
			return __(
				'The flow takes too many steps to build. Simplify the payload.',
				'webhook-craft'
			);
		case 'webhook_craft_data_budget_exceeded':
			return __(
				'The flow reads too much data. Simplify the payload.',
				'webhook-craft'
			);
		case 'webhook_craft_recursion_limit_exceeded':
			return __( 'The payload is nested too deeply.', 'webhook-craft' );
		case 'webhook_craft_evaluation_failed':
			return __( 'The payload could not be built.', 'webhook-craft' );
		case 'webhook_craft_trigger_mismatch':
			return __(
				'The sample does not belong to the chosen trigger.',
				'webhook-craft'
			);
		case 'webhook_craft_not_matched':
			return __(
				'The sample does not pass the conditions.',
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
