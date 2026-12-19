/**
 * Words for the states and outcomes the server reports. Every state is shown in words, never
 * by colour alone; an unknown value from a newer server is shown as its code, which is safe.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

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

/**
 * A server time (RFC 3339, UTC) in the browser's locale, or a dash.
 *
 * @param value Time.
 */
export function timeLabel( value: string | null ): string {
	if ( value === null ) {
		return '—';
	}

	const date = new Date( value );
	return Number.isNaN( date.getTime() ) ? value : date.toLocaleString();
}

/**
 * The last result of a delivery: the HTTP status and/or the stable error code.
 *
 * @param httpStatus HTTP status, if any.
 * @param errorCode  Error code, if any.
 */
export function resultLabel(
	httpStatus: number | null,
	errorCode: string | null
): string {
	if ( httpStatus !== null && errorCode !== null ) {
		return sprintf(
			/* translators: 1: HTTP status, 2: error code. */
			__( 'HTTP %1$d, %2$s', 'webhook-craft' ),
			httpStatus,
			errorCode
		);
	}

	if ( httpStatus !== null ) {
		return sprintf(
			/* translators: %d: HTTP status. */
			__( 'HTTP %d', 'webhook-craft' ),
			httpStatus
		);
	}

	return errorCode ?? '—';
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
