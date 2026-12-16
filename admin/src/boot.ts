/**
 * Server-provided boot data.
 *
 * The server prints a small, non-secret status snapshot before the admin script. It is
 * treated as untrusted input: anything malformed falls back to "unknown" instead of
 * throwing, so the screen can always render.
 */

export type MasterKeyStatus = 'ready' | 'missing' | 'malformed' | 'unknown';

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
}

const MASTER_KEY_STATUSES: readonly MasterKeyStatus[] = [
	'ready',
	'missing',
	'malformed',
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
	};
}
