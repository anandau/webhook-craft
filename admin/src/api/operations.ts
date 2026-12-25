/**
 * Credentials, settings and health (ADR-0020). Secrets are write-only: they are sent to the
 * server and never come back. Answers are parsed defensively.
 */

/**
 * Internal dependencies
 */
import type { Client } from './client';
import { bool, int, list, nint, nstr, obj, str } from './parse';

/**
 * The send gate as the screens name it. The server sends null when sending is allowed and the
 * blocking reason's code otherwise; anything else is unknown.
 *
 * @param raw `send_gate` as received.
 */
function sendGate( raw: unknown ): string {
	if ( raw === null ) {
		return 'allowed';
	}

	return typeof raw === 'string' && raw !== '' ? raw : 'unknown';
}

export const CREDENTIAL_TYPES = [
	'bearer',
	'basic',
	'api_key_header',
] as const;

export type CredentialType = ( typeof CREDENTIAL_TYPES )[ number ];

/**
 * The secret members a type takes, in the order the server expects (`CredentialRules`).
 *
 * @param type Type.
 */
export function secretMembers( type: CredentialType ): string[] {
	switch ( type ) {
		case 'basic':
			return [ 'username', 'password' ];
		case 'api_key_header':
			return [ 'value' ];
		default:
			return [ 'token' ];
	}
}

export interface Credential {
	id: number;
	uuid: string;
	name: string;
	type: string;
	header: string | null;
	active: boolean;
	createdAt: string | null;
	updatedAt: string | null;
	revokedAt: string | null;
	/** Enabled flows that use it; null when unknown. */
	references: number | null;
}

export interface CredentialPage {
	items: Credential[];
	total: number;
	totalPages: number;
}

export function parseCredential( raw: unknown ): Credential {
	const data = obj( raw );
	return {
		id: int( data.id ),
		uuid: str( data.uuid ),
		name: str( data.name ),
		type: str( data.type ),
		header: nstr( data.header ),
		active: bool( data.active ),
		createdAt: nstr( data.created_at ),
		updatedAt: nstr( data.updated_at ),
		revokedAt: nstr( data.revoked_at ),
		references: nint( data.references ),
	};
}

export async function listCredentialPage(
	client: Client,
	status: 'active' | 'revoked' | 'all',
	page: number,
	perPage: number
): Promise< CredentialPage > {
	const { data } = await client.get( 'credentials', {
		status,
		page,
		per_page: perPage,
	} );
	const answer = obj( data );
	return {
		items: list( answer.items ).map( parseCredential ),
		total: int( answer.total ),
		totalPages: int( answer.total_pages, 1 ),
	};
}

export async function createCredential(
	client: Client,
	name: string,
	type: CredentialType,
	secret: Record< string, string >,
	header?: string
): Promise< Credential > {
	const body: Record< string, unknown > = { name, type, secret };
	if ( type === 'api_key_header' ) {
		body.public_config = { header: header ?? '' };
	}

	return parseCredential(
		( await client.send( 'POST', 'credentials', body ) ).data
	);
}

export async function rotateCredential(
	client: Client,
	id: number,
	secret: Record< string, string >
): Promise< Credential > {
	return parseCredential(
		( await client.send( 'PATCH', `credentials/${ id }`, { secret } ) ).data
	);
}

/**
 * Revokes a credential for good. The answer counts the waiting deliveries it blocked; null
 * when they could not be counted.
 *
 * @param client Client.
 * @param id     Credential ID.
 */
export async function revokeCredential(
	client: Client,
	id: number
): Promise< { credential: Credential; blocked: number | null } > {
	const { data } = await client.send( 'DELETE', `credentials/${ id }` );
	return {
		credential: parseCredential( data ),
		blocked: nint( obj( data ).blocked_deliveries ),
	};
}

export interface Settings {
	paused: boolean;
	resumeRequired: boolean;
	origin: { recorded: string | null; current: string; matches: boolean };
	sendGate: string;
	/** Deliveries waiting to be sent; null when it could not be read. */
	waiting: number | null;
	/** Days finished deliveries are kept (ADR-0027). */
	retentionDays: number;
	/** Whether uninstalling deletes the plugin's data. */
	deleteDataOnUninstall: boolean;
	/** Agent tools (ADR-0029, ADR-0030): whether WordPress offers them, and the switches. */
	agentAccess: { available: boolean } & AgentSwitches;
	/** The AI assistant (D94; ADR-0032): the switch, its state and the providers set up. */
	aiAssistant: AiAssistant;
}

/** Why the AI assistant can or cannot be used, checked in this order (ADR-0032 §1). */
export const AI_STATES = [
	'unsupported_wordpress',
	'disabled_by_site',
	'no_provider',
	'switched_off',
	'ready',
] as const;

export type AiState = ( typeof AI_STATES )[ number ];

export interface AiAssistant {
	enabled: boolean;
	state: AiState;
	providers: { id: string; name: string }[];
}

/**
 * The AI assistant's switch, state and set-up providers, as the settings route and the page's
 * boot data give them. An unknown state reads as not available.
 *
 * @param raw Raw value.
 */
export function aiAssistant( raw: unknown ): AiAssistant {
	const data = obj( raw );
	const state = AI_STATES.find( ( known ) => known === data.state );
	return {
		enabled: bool( data.enabled ),
		state: state ?? 'unsupported_wordpress',
		providers: ( Array.isArray( data.providers ) ? data.providers : [] )
			.map( ( provider: unknown ) => obj( provider ) )
			.map( ( provider ) => ( {
				id: str( provider.id ),
				name: str( provider.name ),
			} ) )
			.filter( ( provider ) => provider.id !== '' ),
	};
}

/** The agent tool groups, each with its own switch (D79). */
export const AGENT_GROUPS = [ 'discovery', 'read', 'drafts', 'logs' ] as const;

/**
 * Every agent switch: the tool groups, then `mcp`, which also offers the discovery, read and
 * log tools that are on to MCP clients (D79; ADR-0031). It turns no group on.
 */
export const AGENT_SWITCHES = [ ...AGENT_GROUPS, 'mcp' ] as const;

export type AgentGroup = ( typeof AGENT_GROUPS )[ number ];

export type AgentSwitch = ( typeof AGENT_SWITCHES )[ number ];

export type AgentSwitches = Record< AgentSwitch, boolean >;

/** The retention period's bounds and default, as the server checks them. */
export const RETENTION_DAYS = { min: 1, max: 90, default: 30 } as const;

export function parseSettings( raw: unknown ): Settings {
	const data = obj( raw );
	const origin = obj( data.origin );
	return {
		paused: bool( data.paused ),
		resumeRequired: bool( data.resume_required ),
		origin: {
			recorded: nstr( origin.recorded ),
			current: str( origin.current ),
			matches: bool( origin.matches ),
		},
		sendGate: sendGate( data.send_gate ),
		waiting: nint( data.waiting ),
		retentionDays: int( data.retention_days, RETENTION_DAYS.default ),
		deleteDataOnUninstall: bool( data.delete_data_on_uninstall ),
		agentAccess: {
			available: bool( obj( data.agent_access ).available ),
			discovery: bool( obj( data.agent_access ).discovery ),
			read: bool( obj( data.agent_access ).read ),
			drafts: bool( obj( data.agent_access ).drafts ),
			logs: bool( obj( data.agent_access ).logs ),
			mcp: bool( obj( data.agent_access ).mcp ),
		},
		aiAssistant: aiAssistant( data.ai_assistant ),
	};
}

/** Settings requests in flight, per client: cards that load at once share one request. */
const settingsInFlight = new WeakMap< Client, Promise< Settings > >();

export function getSettings( client: Client ): Promise< Settings > {
	const pending = settingsInFlight.get( client );
	if ( pending !== undefined ) {
		return pending;
	}

	const request = client
		.get( 'settings' )
		.then( ( response ) => parseSettings( response.data ) )
		.finally( () => settingsInFlight.delete( client ) );
	settingsInFlight.set( client, request );
	return request;
}

export interface SettingsChange {
	paused?: boolean;
	acknowledgeResume?: boolean;
	recordOrigin?: boolean;
	/** What happens to deliveries that waited while sending was held. */
	waiting?: 'send' | 'cancel';
	retentionDays?: number;
	deleteDataOnUninstall?: boolean;
	/** Agent tool switches to change; the others are kept. */
	agentAccess?: Partial< AgentSwitches >;
	/** The AI assistant switch. */
	aiAssistant?: boolean;
}

export async function updateSettings(
	client: Client,
	change: SettingsChange
): Promise< Settings > {
	const body: Record< string, unknown > = {};
	if ( change.paused !== undefined ) {
		body.paused = change.paused;
	}
	if ( change.acknowledgeResume === true ) {
		body.acknowledge_resume = true;
	}
	if ( change.recordOrigin === true ) {
		body.record_origin = true;
	}
	if ( change.waiting !== undefined ) {
		body.waiting = change.waiting;
	}
	if ( change.retentionDays !== undefined ) {
		body.retention_days = change.retentionDays;
	}
	if ( change.deleteDataOnUninstall !== undefined ) {
		body.delete_data_on_uninstall = change.deleteDataOnUninstall;
	}
	if ( change.agentAccess !== undefined ) {
		body.agent_access = { ...change.agentAccess };
	}
	if ( change.aiAssistant !== undefined ) {
		body.ai_assistant = change.aiAssistant;
	}

	return parseSettings(
		( await client.send( 'PATCH', 'settings', body ) ).data
	);
}

export interface Health {
	schema: string | null;
	masterKey: { current: string; previous: string };
	/** Records awaiting re-encryption; null when unknown or no key is ready. */
	reencryption: number | null;
	sendGate: string;
	queue: {
		waiting: number | null;
		oldestWaitingAt: string | null;
		/** Due for more than 15 minutes: background jobs are probably not running. */
		overdue: number | null;
		/** Live deliveries that failed or ended unknown in the last 24 hours. */
		problemsLastDay: number | null;
	};
	scheduler: {
		available: boolean;
		watchdogScheduled: boolean | null;
		wpCronDisabled: boolean;
	};
	dispatch: {
		failures: number;
		lastCode: string | null;
		lastAt: string | null;
	};
	/** Retention passes (ADR-0027): counts only. */
	retention: {
		days: number;
		lastRunAt: string | null;
		lastPurged: number;
		/** Cancelled after waiting 7 days, still kept (the retention period); null when unknown. */
		waitingExpired: number | null;
		lastExpiredAt: string | null;
		/** Families kept because they are too large to purge automatically. */
		tooLarge: number;
	};
	/** Whether `phone.normalize` can run here (D57); null when not reported. */
	phoneFormatting: boolean | null;
	/** WooCommerce: its version when active, and why the order triggers are unavailable. */
	woocommerce: { version: string | null; unavailable: string | null };
	/** Agent tools (ADR-0029): calls in the last 24 hours; null when unknown. */
	agents: {
		available: boolean;
		lastDay: { calls: number; refused: number } | null;
	};
	environment: string;
}

export function parseHealth( raw: unknown ): Health {
	const data = obj( raw );
	const key = obj( data.master_key );
	const queue = obj( data.queue );
	const scheduler = obj( data.scheduler );
	const dispatch = obj( data.dispatch );
	const retention = obj( data.retention );
	const watchdog = scheduler.watchdog_scheduled;
	const phone = obj( data.converters ).phone;
	const woocommerce = obj( obj( data.integrations ).woocommerce );
	const agents = obj( data.agents );
	const lastDay = agents.last_day;

	return {
		schema: nstr( data.schema ),
		masterKey: {
			current: str( key.current, 'unknown' ),
			previous: str( key.previous, 'unknown' ),
		},
		reencryption: nint( data.reencryption ),
		sendGate: sendGate( data.send_gate ),
		queue: {
			waiting: nint( queue.waiting ),
			oldestWaitingAt: nstr( queue.oldest_waiting_at ),
			overdue: nint( queue.overdue ),
			problemsLastDay: nint( queue.problems_last_day ),
		},
		scheduler: {
			available: bool( scheduler.available ),
			watchdogScheduled: typeof watchdog === 'boolean' ? watchdog : null,
			wpCronDisabled: bool( scheduler.wp_cron_disabled ),
		},
		dispatch: {
			failures: int( dispatch.failures ),
			lastCode: nstr( dispatch.last_code ),
			lastAt: nstr( dispatch.last_at ),
		},
		retention: {
			days: int( retention.days, RETENTION_DAYS.default ),
			lastRunAt: nstr( retention.last_run_at ),
			lastPurged: int( retention.last_purged ),
			waitingExpired: nint( retention.waiting_expired ),
			lastExpiredAt: nstr( retention.last_expired_at ),
			tooLarge: int( retention.too_large ),
		},
		phoneFormatting: typeof phone === 'boolean' ? phone : null,
		woocommerce: {
			version: nstr( woocommerce.version ),
			unavailable: nstr( woocommerce.unavailable ),
		},
		agents: {
			available: bool( agents.available ),
			lastDay:
				lastDay !== null && typeof lastDay === 'object'
					? {
							calls: int( obj( lastDay ).calls ),
							refused: int( obj( lastDay ).refused ),
						}
					: null,
		},
		environment: str( data.environment, 'unknown' ),
	};
}

export async function getHealth( client: Client ): Promise< Health > {
	return parseHealth( ( await client.get( 'health' ) ).data );
}

/**
 * The diagnostics file (§14.4): the health facts and the software versions, as the server
 * wrote them. It holds no URL, payload, secret or personal data, so it is saved unchanged.
 *
 * @param client REST client.
 */
export async function getDiagnostics( client: Client ): Promise< unknown > {
	return ( await client.get( 'diagnostics' ) ).data;
}
