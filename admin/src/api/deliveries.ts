/**
 * Delivery history, cancel, replay and test sends (ADR-0021). Answers are parsed defensively:
 * they hold identifiers, states, codes, times and a masked request, never a body, a header
 * value, an idempotency key or a secret. The one exception is an explicit, audited reveal
 * (ADR-0028), which is never stored by the client.
 */

/**
 * Internal dependencies
 */
import type { Client } from './client';
import { sampleReference } from './flows';
import type { Sample } from './flows';
import { bool, int, list, nint, nstr, obj, str } from './parse';

export const DELIVERY_STATES = [
	'queued',
	'retry_wait',
	'sending',
	'delivered',
	'failed',
	'unknown',
	'blocked',
	'cancelled',
	'preparation_failed',
] as const;

export type DeliveryState = ( typeof DELIVERY_STATES )[ number ];

/** States a delivery can still leave; only these can be cancelled. */
export const WAITING_STATES: readonly string[] = [ 'queued', 'retry_wait' ];

export interface DeliverySummary {
	id: number;
	uuid: string;
	flowId: number | null;
	triggerId: string | null;
	source: { type: string; id: number | null } | null;
	/** One of DELIVERY_STATES, or another code a newer server sent. */
	status: string;
	isTest: boolean;
	attemptCount: number;
	maxAttempts: number;
	lastHttpStatus: number | null;
	lastErrorCode: string | null;
	parentId: number | null;
	replayMode: string | null;
	createdAt: string | null;
	nextAttemptAt: string | null;
	terminalAt: string | null;
}

export interface DeliveryRequest {
	method: string;
	urlMasked: string;
	headerNames: string[];
	contentType: string | null;
	bodyBytes: number | null;
	authentication: string;
	timeout: number | null;
	idempotencyHeader: boolean;
}

export interface Attempt {
	attemptNo: number;
	startedAt: string | null;
	finishedAt: string | null;
	outcome: string;
	httpStatus: number | null;
	durationMs: number | null;
	errorCode: string | null;
}

export interface DeliveryDetail extends DeliverySummary {
	revisionId: number | null;
	/** The flow's name; null when the flow was deleted or the server did not say. */
	flowName: string | null;
	/** `safe_only` or `at_least_once`; null when the server did not say. */
	retryMode: string | null;
	eventUuid: string | null;
	hasRequest: boolean;
	request: DeliveryRequest | null;
	attempts: Attempt[];
	replay: {
		/** Why it cannot be replayed, or null when it can. */
		blocker: string | null;
		defaultMode: 'preserve' | 'new' | null;
		/** Replays written so far; sent back as `expected_replays`. */
		count: number;
	};
}

export interface DeliveryQuery {
	page: number;
	perPage: number;
	flowId?: number;
	status?: string;
	kind?: 'live' | 'test';
}

export interface DeliveryPage {
	items: DeliverySummary[];
	total: number;
	totalPages: number;
}

export function parseDeliverySummary( raw: unknown ): DeliverySummary {
	const data = obj( raw );
	const source =
		data.source === null || data.source === undefined
			? null
			: obj( data.source );

	return {
		id: int( data.id ),
		uuid: str( data.uuid ),
		flowId: nint( data.flow_id ),
		triggerId: nstr( data.trigger_id ),
		source:
			source === null
				? null
				: { type: str( source.type ), id: nint( source.id ) },
		status: str( data.status, 'unknown' ),
		isTest: bool( data.is_test ),
		attemptCount: int( data.attempt_count ),
		maxAttempts: int( data.max_attempts ),
		lastHttpStatus: nint( data.last_http_status ),
		lastErrorCode: nstr( data.last_error_code ),
		parentId: nint( data.parent_id ),
		replayMode: nstr( data.replay_mode ),
		createdAt: nstr( data.created_at ),
		nextAttemptAt: nstr( data.next_attempt_at ),
		terminalAt: nstr( data.terminal_at ),
	};
}

function parseRequest( raw: unknown ): DeliveryRequest | null {
	if ( raw === null || typeof raw !== 'object' || Array.isArray( raw ) ) {
		return null;
	}

	const data = obj( raw );
	return {
		method: str( data.method ),
		urlMasked: str( data.url_masked ),
		headerNames: list( data.header_names ).filter(
			( name ): name is string => typeof name === 'string'
		),
		contentType: nstr( data.content_type ),
		bodyBytes: nint( data.body_bytes ),
		authentication: str( data.authentication, 'none' ),
		timeout: nint( data.timeout ),
		idempotencyHeader: bool( data.idempotency_header ),
	};
}

export function parseDeliveryDetail( raw: unknown ): DeliveryDetail {
	const data = obj( raw );
	const replay = obj( data.replay );
	const mode = replay.default_mode;

	return {
		...parseDeliverySummary( raw ),
		revisionId: nint( data.revision_id ),
		flowName: nstr( data.flow_name ),
		retryMode: nstr( data.retry_mode ),
		eventUuid: nstr( data.event_uuid ),
		hasRequest: bool( data.has_request ),
		request: parseRequest( data.request ),
		attempts: list( data.attempts ).map( ( entry ) => {
			const attempt = obj( entry );
			return {
				attemptNo: int( attempt.attempt_no ),
				startedAt: nstr( attempt.started_at ),
				finishedAt: nstr( attempt.finished_at ),
				outcome: str( attempt.outcome, 'unknown' ),
				httpStatus: nint( attempt.http_status ),
				durationMs: nint( attempt.duration_ms ),
				errorCode: nstr( attempt.error_code ),
			};
		} ),
		replay: {
			// A malformed answer must not offer a replay: an unknown blocker blocks it.
			blocker:
				replay.blocker === null
					? null
					: str(
							replay.blocker,
							'webhook_craft_delivery_not_replayable'
						),
			defaultMode: mode === 'preserve' || mode === 'new' ? mode : null,
			count: int( replay.count ),
		},
	};
}

export async function listDeliveries(
	client: Client,
	query: DeliveryQuery
): Promise< DeliveryPage > {
	const { data } = await client.get( 'deliveries', {
		page: query.page,
		per_page: query.perPage,
		flow_id: query.flowId,
		status: query.status,
		kind: query.kind,
	} );
	const page = obj( data );

	return {
		items: list( page.items ).map( parseDeliverySummary ),
		total: int( page.total ),
		totalPages: int( page.total_pages, 1 ),
	};
}

export async function getDelivery(
	client: Client,
	id: number
): Promise< DeliveryDetail > {
	return parseDeliveryDetail(
		( await client.get( `deliveries/${ id }` ) ).data
	);
}

/**
 * Cancels a queued or retrying delivery.
 *
 * @param client Client.
 * @param id     Delivery ID.
 */
export async function cancelDelivery(
	client: Client,
	id: number
): Promise< void > {
	await client.send( 'POST', `deliveries/${ id }/cancel`, {
		confirm: true,
	} );
}

export interface RevealedRequest {
	method: string;
	url: string;
	headers: { name: string; value: string }[];
	contentType: string | null;
	/** Null when there is no body, or it is not text. */
	body: string | null;
	bodyBytes: number | null;
	authentication: string;
}

export function parseRevealed( raw: unknown ): RevealedRequest {
	const data = obj( raw );
	return {
		method: str( data.method ),
		url: str( data.url ),
		headers: list( data.headers ).map( ( header ) => {
			const item = obj( header );
			return { name: str( item.name ), value: str( item.value ) };
		} ),
		contentType: nstr( data.content_type ),
		body: nstr( data.body ),
		bodyBytes: nint( data.body_bytes ),
		authentication: str( data.authentication, 'none' ),
	};
}

/**
 * Reveals a delivery's frozen request. The server records who revealed it and when, never
 * the content, and answers with `no-store`.
 *
 * @param client Client.
 * @param id     Delivery ID.
 */
export async function revealDelivery(
	client: Client,
	id: number
): Promise< RevealedRequest > {
	return parseRevealed(
		(
			await client.send( 'POST', `deliveries/${ id }/reveal`, {
				confirm: true,
			} )
		).data
	);
}

export interface Queued {
	id: number;
	status: string;
	isTest: boolean;
	parentId: number | null;
}

function parseQueued( raw: unknown ): Queued {
	const data = obj( raw );
	return {
		id: int( data.id ),
		status: str( data.status, 'queued' ),
		isTest: bool( data.is_test ),
		parentId: nint( data.parent_id ),
	};
}

/**
 * Queues a replay of a finished delivery, naming the replay count the administrator saw, so
 * a second confirmation from the same view is refused rather than sent twice (D41).
 *
 * @param client          Client.
 * @param id              Delivery ID.
 * @param mode            Idempotency key: keep the original or use a new one.
 * @param expectedReplays The detail's replay count.
 */
export async function replayDelivery(
	client: Client,
	id: number,
	mode: 'preserve' | 'new',
	expectedReplays: number
): Promise< Queued > {
	return parseQueued(
		(
			await client.send( 'POST', `deliveries/${ id }/replay`, {
				confirm: true,
				mode,
				expected_replays: expectedReplays,
			} )
		).data
	);
}

/**
 * Queues a test send of a flow's published revision with a synthetic sample (D37).
 *
 * @param client     Client.
 * @param flowId     Flow ID.
 * @param revisionId
 * @param sample     A synthetic sample ID, or a post the user may read; the server's default
 *                   synthetic sample when omitted.
 */
export async function sendTest(
	client: Client,
	flowId: number,
	revisionId: number,
	sample?: Sample
): Promise< Queued > {
	// The server refuses another published revision than the one confirmed.
	const body: Record< string, unknown > = {
		confirm: true,
		flow_id: flowId,
		revision_id: revisionId,
	};
	if ( sample !== undefined ) {
		body.sample = sampleReference( sample );
	}

	return parseQueued(
		( await client.send( 'POST', 'test-deliveries', body ) ).data
	);
}
