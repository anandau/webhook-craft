/**
 * Words for the states and outcomes the server reports. Every state is shown in words, never
 * by colour alone; an unknown value from a newer server is shown as its code, which is safe.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * A delivery's state, in the canonical vocabulary of ARCHITECTURE.md §11. "Accepted" means
 * the destination answered with success; it is not a receipt of processing.
 *
 * @param state State code.
 */
export function deliveryStateLabel( state: string ): string {
	switch ( state ) {
		case 'queued':
			return __( 'Queued', 'webhook-craft' );
		case 'retry_wait':
			return __( 'Waiting to retry', 'webhook-craft' );
		case 'sending':
			return __( 'Sending', 'webhook-craft' );
		case 'delivered':
			return __( 'Accepted by the destination', 'webhook-craft' );
		case 'failed':
			return __( 'Failed', 'webhook-craft' );
		case 'unknown':
			return __( 'Uncertain (may have arrived)', 'webhook-craft' );
		case 'blocked':
			return __( 'Blocked', 'webhook-craft' );
		case 'cancelled':
			return __( 'Cancelled', 'webhook-craft' );
		case 'preparation_failed':
			return __( 'Could not be prepared', 'webhook-craft' );
		default:
			return state;
	}
}

/**
 * One attempt's outcome.
 *
 * @param outcome Outcome code.
 */
export function attemptOutcomeLabel( outcome: string ): string {
	switch ( outcome ) {
		case 'sending':
			return __( 'Sending', 'webhook-craft' );
		case 'delivered':
			return __( 'Accepted', 'webhook-craft' );
		case 'http_error':
			return __( 'Error answer', 'webhook-craft' );
		case 'not_sent':
			return __( 'Not sent', 'webhook-craft' );
		case 'unknown':
			return __( 'No answer (may have arrived)', 'webhook-craft' );
		case 'blocked':
			return __( 'Blocked', 'webhook-craft' );
		case 'cancelled':
			return __( 'Cancelled', 'webhook-craft' );
		case 'lease_expired':
			return __( 'Interrupted', 'webhook-craft' );
		default:
			return outcome;
	}
}

export { relativeTimeLabel, timeLabel } from './time';

/**
 * The usual meaning of an HTTP status a receiver answers with, in a few words.
 *
 * @param status HTTP status.
 */
export function httpReason( status: number ): string | null {
	switch ( status ) {
		case 400:
			return __( 'bad request', 'webhook-craft' );
		case 401:
			return __( 'not authorised', 'webhook-craft' );
		case 403:
			return __( 'forbidden', 'webhook-craft' );
		case 404:
			return __( 'not found', 'webhook-craft' );
		case 405:
			return __( 'method not allowed', 'webhook-craft' );
		case 408:
			return __( 'request timeout', 'webhook-craft' );
		case 409:
			return __( 'conflict', 'webhook-craft' );
		case 410:
			return __( 'gone', 'webhook-craft' );
		case 413:
			return __( 'too large', 'webhook-craft' );
		case 415:
			return __( 'unsupported content type', 'webhook-craft' );
		case 422:
			return __( 'data rejected', 'webhook-craft' );
		case 429:
			return __( 'too many requests', 'webhook-craft' );
		case 500:
			return __( 'server error', 'webhook-craft' );
		case 502:
			return __( 'bad gateway', 'webhook-craft' );
		case 503:
			return __( 'unavailable', 'webhook-craft' );
		case 504:
			return __( 'gateway timeout', 'webhook-craft' );
		default:
			return null;
	}
}

/**
 * What a delivery error code means, in a few words; the code itself when it has none.
 *
 * @param code Stable error code.
 */
export function deliveryErrorLabel( code: string ): string {
	switch ( code ) {
		case 'webhook_craft_timeout':
			return __( 'No answer in time', 'webhook-craft' );
		case 'webhook_craft_connect_failed':
			return __( 'Could not connect', 'webhook-craft' );
		case 'webhook_craft_dns_failed':
			return __( 'Address not found', 'webhook-craft' );
		case 'webhook_craft_tls_failed':
			return __( 'Secure connection failed', 'webhook-craft' );
		case 'webhook_craft_transport_error':
			return __( 'Connection problem', 'webhook-craft' );
		case 'webhook_craft_response_malformed':
			return __( 'Unreadable answer', 'webhook-craft' );
		case 'webhook_craft_http_redirect_blocked':
			return __( 'Redirect not followed', 'webhook-craft' );
		case 'webhook_craft_destination_not_public':
		case 'webhook_craft_destination_blocked':
		case 'webhook_craft_destination_not_allowed':
			return __( 'Address not allowed', 'webhook-craft' );
		case 'webhook_craft_pin_failed':
			return __( 'Address changed while sending', 'webhook-craft' );
		case 'webhook_craft_credential_unavailable':
		case 'webhook_craft_credential_revoked':
		case 'webhook_craft_credential_unreadable':
			return __( 'Credential revoked or unreadable', 'webhook-craft' );
		case 'webhook_craft_cancelled_by_admin':
			return __( 'Cancelled by an administrator', 'webhook-craft' );
		case 'webhook_craft_cancelled_on_review':
			return __( 'Cancelled when sending resumed', 'webhook-craft' );
		case 'webhook_craft_flow_disabled':
			return __( 'Flow disabled', 'webhook-craft' );
		case 'webhook_craft_request_unreadable':
			return __( 'Stored request unreadable', 'webhook-craft' );
		case 'webhook_craft_lease_lost':
			return __( 'Interrupted while sending', 'webhook-craft' );
		default:
			return code;
	}
}

/**
 * The last result of a delivery: the HTTP status with its usual meaning, and the error in
 * words when it says more than the status.
 *
 * @param httpStatus HTTP status, if any.
 * @param errorCode  Error code, if any.
 */
export function resultLabel(
	httpStatus: number | null,
	errorCode: string | null
): string {
	const http =
		httpStatus === null
			? null
			: [ `HTTP ${ httpStatus }`, httpReason( httpStatus ) ]
					.filter( ( part ) => part !== null )
					.join( ' ' );
	const error =
		errorCode === null || errorCode === `webhook_craft_http_${ httpStatus }`
			? null
			: deliveryErrorLabel( errorCode );

	if ( http !== null && error !== null ) {
		return `${ http } · ${ error }`;
	}

	return http ?? error ?? '—';
}

/**
 * What a finished or waiting delivery's result means and what to do about it, for the
 * delivery's page. Null when there is nothing to add.
 *
 * @param delivery                The delivery.
 * @param delivery.status         Its state.
 * @param delivery.lastHttpStatus Last HTTP status.
 * @param delivery.lastErrorCode  Last error code.
 * @param delivery.retryMode      Its retry mode, when known.
 * @param delivery.attemptCount   Attempts made.
 * @param delivery.maxAttempts    Attempts allowed.
 * @param delivery.isTest         Whether it is a test send.
 */
export function resultHint( delivery: {
	status: string;
	lastHttpStatus: number | null;
	lastErrorCode: string | null;
	retryMode: string | null;
	attemptCount: number;
	maxAttempts: number;
	isTest: boolean;
} ): string | null {
	const status = delivery.lastHttpStatus;
	const temporary =
		status === 408 ||
		status === 429 ||
		( status !== null && status >= 500 );

	if ( delivery.status === 'retry_wait' ) {
		return status === 429
			? __(
					'The receiver asked to slow down. The next attempt waits at least as long as it asked.',
					'webhook-craft'
				)
			: __(
					'The last attempt did not succeed. The next attempt is scheduled; nothing needs to be done yet.',
					'webhook-craft'
				);
	}

	if ( delivery.status !== 'failed' ) {
		return null;
	}

	if ( status === 401 || status === 403 ) {
		return __(
			"The receiver refused the credentials. Check the credential chosen on the flow's Destination tab, or replace its secret on the Credentials screen, then replay this delivery.",
			'webhook-craft'
		);
	}
	if ( status === 404 || status === 410 ) {
		return __(
			"The receiver says this address does not exist, or no longer exists. Check the address on the flow's Destination tab.",
			'webhook-craft'
		);
	}
	if ( status === 400 || status === 415 || status === 422 ) {
		return __(
			'The receiver did not accept the data. Compare the payload with what the receiver expects; Reveal request shows exactly what was sent.',
			'webhook-craft'
		);
	}
	if ( temporary && delivery.isTest ) {
		return __(
			'The receiver had a temporary problem. A test send makes one attempt only; try again later.',
			'webhook-craft'
		);
	}
	if (
		temporary &&
		delivery.retryMode === 'safe_only' &&
		delivery.attemptCount < delivery.maxAttempts
	) {
		return __(
			'The receiver had a temporary problem. It was not retried on purpose: this flow retries only when it is sure the receiver did nothing, and an error answer cannot prove that. If the receiver handles repeated requests safely, set "Retry" on the flow\'s Delivery tab to "Also after error answers and timeouts". You can also replay this delivery.',
			'webhook-craft'
		);
	}
	if ( temporary ) {
		return __(
			'The receiver kept answering with a temporary error until every attempt was used. Replay this delivery once the receiver works again.',
			'webhook-craft'
		);
	}
	if ( delivery.lastErrorCode === 'webhook_craft_http_redirect_blocked' ) {
		return __(
			"The receiver answered with a redirect, which is never followed. Put the final address on the flow's Destination tab.",
			'webhook-craft'
		);
	}
	if (
		delivery.lastErrorCode === 'webhook_craft_connect_failed' ||
		delivery.lastErrorCode === 'webhook_craft_dns_failed' ||
		delivery.lastErrorCode === 'webhook_craft_tls_failed'
	) {
		return __(
			'The receiver could not be reached. Check that the address is right and the receiver is online.',
			'webhook-craft'
		);
	}

	return null;
}

export function masterKeyLabel( status: string ): string {
	switch ( status ) {
		case 'ready':
			return __( 'Configured', 'webhook-craft' );
		case 'missing':
			return __( 'Not configured', 'webhook-craft' );
		case 'malformed':
			return __(
				'Configured but invalid (expected 32 bytes, base64)',
				'webhook-craft'
			);
		default:
			return __( 'Unknown', 'webhook-craft' );
	}
}

export function databaseSchemaLabel( status: string ): string {
	switch ( status ) {
		case 'current':
			return __( 'Up to date', 'webhook-craft' );
		case 'pending':
			return __(
				'Update pending (delivery stays off until it completes)',
				'webhook-craft'
			);
		case 'newer':
			return __(
				'Newer than this plugin version (delivery stays off)',
				'webhook-craft'
			);
		default:
			return __( 'Unknown', 'webhook-craft' );
	}
}

/**
 * Why sending is held, in words; "On" when nothing holds it. A code this version does not
 * know is shown as it is.
 *
 * @param status Send gate reason.
 */
export function sendGateLabel( status: string ): string {
	switch ( status ) {
		case 'allowed':
			return __( 'On', 'webhook-craft' );
		case 'webhook_craft_paused':
			return __(
				'Held: an administrator paused sending',
				'webhook-craft'
			);
		case 'webhook_craft_not_production':
			return __(
				'Held: the environment type is not production',
				'webhook-craft'
			);
		case 'webhook_craft_outbound_disabled':
			return __(
				'Held: WEBHOOK_CRAFT_OUTBOUND_ENABLED is not set to true',
				'webhook-craft'
			);
		case 'webhook_craft_origin_unrecorded':
			return __(
				'Held: the site origin is not recorded yet',
				'webhook-craft'
			);
		case 'webhook_craft_origin_mismatch':
			return __(
				'Held: the site address changed since the origin was recorded (a clone or a move)',
				'webhook-craft'
			);
		case 'webhook_craft_resume_required':
			return __(
				'Held: deliveries were waiting when the plugin was reactivated; resuming needs an acknowledgement',
				'webhook-craft'
			);
		case 'webhook_craft_curl_unavailable':
			return __(
				'Held: WordPress cannot send with cURL, so the destination address cannot be pinned',
				'webhook-craft'
			);
		case 'webhook_craft_proxy_configured':
			return __( 'Held: an HTTP proxy is configured', 'webhook-craft' );
		case 'webhook_craft_schema_not_current':
			return __(
				'Off until the database schema is up to date',
				'webhook-craft'
			);
		case 'unknown':
			return __( 'Unknown', 'webhook-craft' );
		default:
			return status;
	}
}

export function credentialTypeLabel( type: string ): string {
	switch ( type ) {
		case 'bearer':
			return __( 'Bearer token', 'webhook-craft' );
		case 'basic':
			return __( 'Basic authentication', 'webhook-craft' );
		case 'api_key_header':
			return __( 'API key in a header', 'webhook-craft' );
		default:
			return type;
	}
}
