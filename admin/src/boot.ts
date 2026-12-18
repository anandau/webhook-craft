/**
 * Server-provided boot data.
 *
 * The server prints a small, non-secret status snapshot before the admin script. It is
 * treated as untrusted input: anything malformed falls back to "unknown" instead of
 * throwing, so the screen can always render.
 */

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
