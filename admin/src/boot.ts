/**
 * Server-provided boot data.
 *
 * The server prints a small, non-secret status snapshot before the admin script. It is
 * treated as untrusted input: anything malformed falls back to "unknown" instead of
 * throwing, so the screen can always render.
 */

import { languageTag, siteTimeZone } from './time';
import type { SiteTime } from './time';
import { aiAssistant } from './api/operations';
import type { AiAssistant } from './api/operations';

export type MasterKeyStatus = 'ready' | 'missing' | 'malformed' | 'unknown';

export type DatabaseSchemaStatus = 'current' | 'pending' | 'newer' | 'unknown';

export type OutboundDeliveryStatus =
	| 'allowed'
	| 'webhook_craft_not_production'
	| 'webhook_craft_outbound_disabled'
	| 'webhook_craft_origin_unrecorded'
	| 'webhook_craft_origin_mismatch'
	| 'webhook_craft_resume_required'
	| 'webhook_craft_curl_unavailable'
	| 'webhook_craft_proxy_configured'
	| 'webhook_craft_schema_not_current'
	| 'unknown';

export interface SystemStatus {
	pluginVersion: string;
	phpVersion: string;
	wordpressVersion: string;
	environmentType: string;
	multisite: boolean;
	woocommerceVersion: string | null;
	abilitiesApi: boolean;
	aiClient: boolean;
	sodium: boolean;
	masterKey: MasterKeyStatus;
	databaseSchema: DatabaseSchemaStatus;
	outboundDelivery: OutboundDeliveryStatus;
}

const MASTER_KEY_STATUSES: readonly MasterKeyStatus[] = [
	'ready',
	'missing',
	'malformed',
];

const DATABASE_SCHEMA_STATUSES: readonly DatabaseSchemaStatus[] = [
	'current',
	'pending',
	'newer',
];

const OUTBOUND_DELIVERY_STATUSES: readonly OutboundDeliveryStatus[] = [
	'allowed',
	'webhook_craft_not_production',
	'webhook_craft_outbound_disabled',
	'webhook_craft_origin_unrecorded',
	'webhook_craft_origin_mismatch',
	'webhook_craft_resume_required',
	'webhook_craft_curl_unavailable',
	'webhook_craft_proxy_configured',
	'webhook_craft_schema_not_current',
];

function str( value: unknown ): string {
	return typeof value === 'string' && value !== '' ? value : 'unknown';
}

function bool( value: unknown ): boolean {
	return value === true;
}

export function parseSystemStatus( raw: unknown ): SystemStatus {
	const data: Record< string, unknown > =
		typeof raw === 'object' && raw !== null && ! Array.isArray( raw )
			? ( raw as Record< string, unknown > )
			: {};

	const masterKey = MASTER_KEY_STATUSES.find(
		( status ) => status === data.masterKey
	);

	const databaseSchema = DATABASE_SCHEMA_STATUSES.find(
		( status ) => status === data.databaseSchema
	);

	const outboundDelivery = OUTBOUND_DELIVERY_STATUSES.find(
		( status ) => status === data.outboundDelivery
	);

	return {
		pluginVersion: str( data.pluginVersion ),
		phpVersion: str( data.phpVersion ),
		wordpressVersion: str( data.wordpressVersion ),
		environmentType: str( data.environmentType ),
		multisite: bool( data.multisite ),
		woocommerceVersion:
			typeof data.woocommerceVersion === 'string' &&
			data.woocommerceVersion !== ''
				? data.woocommerceVersion
				: null,
		abilitiesApi: bool( data.abilitiesApi ),
		aiClient: bool( data.aiClient ),
		sodium: bool( data.sodium ),
		masterKey: masterKey ?? 'unknown',
		databaseSchema: databaseSchema ?? 'unknown',
		outboundDelivery: outboundDelivery ?? 'unknown',
	};
}

/**
 * What the admin application needs besides the status snapshot: where the REST API is, the
 * nonce that WordPress's cookie authentication needs (never an authorization on its own),
 * and which plugin capabilities the current user holds. The server checks every request
 * again; capabilities here only decide what the screens offer.
 */
export interface Capabilities {
	manageFlows: boolean;
	manageCredentials: boolean;
	viewLogs: boolean;
	sendTests: boolean;
	replay: boolean;
	manageSettings: boolean;
	viewSensitive: boolean;
}

export interface Boot {
	status: SystemStatus;
	restRoot: string;
	nonce: string;
	adminUrl: string;
	capabilities: Capabilities;
	/** Site timezone and the user's language, for every time shown. */
	siteTime: SiteTime;
	/**
	 * The AI assistant as the page opened; null for a user who cannot use it (it needs both
	 * managing flows and managing settings).
	 */
	aiAssistant: AiAssistant | null;
}

function record( raw: unknown ): Record< string, unknown > {
	return typeof raw === 'object' && raw !== null && ! Array.isArray( raw )
		? ( raw as Record< string, unknown > )
		: {};
}

/**
 * Same-origin URLs only: anything else is dropped, so a tampered boot value cannot send the
 * nonce elsewhere.
 *
 * @param value  Raw value.
 * @param origin The page's origin.
 */
function sameOrigin( value: unknown, origin: string ): string {
	if ( typeof value !== 'string' || value === '' ) {
		return '';
	}

	try {
		const url = new URL( value, origin );
		return url.origin === origin ? url.toString() : '';
	} catch {
		return '';
	}
}

export function parseBoot( raw: unknown, origin: string ): Boot {
	const data = record( raw );
	const can = record( data.capabilities );

	return {
		status: parseSystemStatus( raw ),
		restRoot: sameOrigin( data.restRoot, origin ),
		nonce:
			typeof data.nonce === 'string' &&
			/^[0-9a-f]{1,32}$/i.test( data.nonce )
				? data.nonce
				: '',
		adminUrl: sameOrigin( data.adminUrl, origin ),
		capabilities: {
			manageFlows: bool( can.manageFlows ),
			manageCredentials: bool( can.manageCredentials ),
			viewLogs: bool( can.viewLogs ),
			sendTests: bool( can.sendTests ),
			replay: bool( can.replay ),
			manageSettings: bool( can.manageSettings ),
			viewSensitive: bool( can.viewSensitive ),
		},
		siteTime: {
			timeZone: siteTimeZone( data.timeZone ),
			locale: languageTag( data.locale ),
		},
		aiAssistant:
			typeof data.aiAssistant === 'object' && data.aiAssistant !== null
				? aiAssistant( data.aiAssistant )
				: null,
	};
}
