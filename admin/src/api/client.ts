/**
 * A small client for the plugin's REST routes (`webhook-craft/v1`).
 *
 * Requests use the WordPress login cookie and the REST nonce; the server checks the user's
 * capabilities on every route. Errors become `ApiError` with the route's stable code,
 * never a message built from a value.
 */

export interface ErrorDetail {
	code: string;
	pointer: string;
	offset?: number;
}

export class ApiError extends Error {
	readonly code: string;

	readonly status: number;

	readonly details: ErrorDetail[];

	constructor( code: string, status: number, details: ErrorDetail[] = [] ) {
		super( code );
		this.name = 'ApiError';
		this.code = code;
		this.status = status;
		this.details = details;
	}
}

export interface ApiResponse {
	data: unknown;
	headers: Headers;
	status: number;
}

export type Query = Record< string, string | number | boolean | undefined >;

export interface Client {
	get: ( path: string, query?: Query ) => Promise< ApiResponse >;
	send: (
		method: 'POST' | 'PATCH' | 'DELETE',
		path: string,
		body?: Record< string, unknown >
	) => Promise< ApiResponse >;
}

/**
 * A route's URL under the REST root. Works with pretty permalinks
 * (`/wp-json/webhook-craft/v1/`) and with plain ones (`?rest_route=/webhook-craft/v1/`).
 *
 * @param root  REST root of the namespace.
 * @param path  Route below it, without a leading slash.
 * @param query Query parameters; undefined ones are left out.
 */
export function endpoint(
	root: string,
	path: string,
	query: Query = {}
): string {
	const url = new URL( root );
	const route = url.searchParams.get( 'rest_route' );
	if ( route !== null ) {
		url.searchParams.set(
			'rest_route',
			route.replace( /\/+$/, '' ) + '/' + path
		);
	} else {
		url.pathname = url.pathname.replace( /\/+$/, '' ) + '/' + path;
	}

	for ( const [ key, value ] of Object.entries( query ) ) {
		if ( value !== undefined ) {
			url.searchParams.set( key, String( value ) );
		}
	}

	return url.toString();
}

function errorDetails( data: Record< string, unknown > ): ErrorDetail[] {
	const inner = data.data;
	const errors =
		typeof inner === 'object' && inner !== null
			? ( inner as Record< string, unknown > ).errors
			: undefined;
	if ( ! Array.isArray( errors ) ) {
		return [];
	}

	return errors.flatMap( ( entry: unknown ): ErrorDetail[] => {
		if ( typeof entry !== 'object' || entry === null ) {
			return [];
		}

		const item = entry as Record< string, unknown >;
		if ( typeof item.code !== 'string' ) {
			return [];
		}

		const detail: ErrorDetail = {
			code: item.code,
			pointer: typeof item.pointer === 'string' ? item.pointer : '',
		};
		if ( typeof item.offset === 'number' ) {
			detail.offset = item.offset;
		}

		return [ detail ];
	} );
}

/**
 * A client over `fetch`.
 *
 * @param root    REST root of the namespace.
 * @param nonce   REST nonce.
 * @param fetcher The fetch function; tests pass a fake.
 */
export function createClient(
	root: string,
	nonce: string,
	fetcher: typeof fetch = ( ...args ) => window.fetch( ...args )
): Client {
	async function request(
		method: string,
		url: string,
		body?: Record< string, unknown >
	): Promise< ApiResponse > {
		const headers: Record< string, string > = {
			Accept: 'application/json',
			'X-WP-Nonce': nonce,
		};
		const init: RequestInit = {
			method,
			headers,
			credentials: 'same-origin',
		};
		if ( body !== undefined ) {
			headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( body );
		}

		let response: Response;
		try {
			response = await fetcher( url, init );
		} catch {
			throw new ApiError( 'webhook_craft_network_error', 0 );
		}

		let data: unknown = null;
		try {
			data = await response.json();
		} catch {
			data = null;
		}

		if ( ! response.ok ) {
			const error =
				typeof data === 'object' && data !== null
					? ( data as Record< string, unknown > )
					: {};
			throw new ApiError(
				typeof error.code === 'string'
					? error.code
					: 'webhook_craft_http_error',
				response.status,
				errorDetails( error )
			);
		}

		return { data, headers: response.headers, status: response.status };
	}

	const url = ( path: string, query?: Query ): string => {
		if ( root === '' ) {
			throw new ApiError( 'webhook_craft_client_not_configured', 0 );
		}
		return endpoint( root, path, query );
	};

	return {
		get: async ( path, query ) => request( 'GET', url( path, query ) ),
		send: async ( method, path, body ) =>
			request( method, url( path ), body ),
	};
}
