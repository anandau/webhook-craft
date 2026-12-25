/**
 * Rendering helpers for component tests, with React's own `act` (no extra test library),
 * and a fake REST client that answers from a table and records what was sent.
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import type { ReactElement } from 'react';

import type { ApiResponse, Client, Query } from '../src/api/client';
import { ApiError } from '../src/api/client';

(
	globalThis as unknown as { IS_REACT_ACT_ENVIRONMENT: boolean }
 ).IS_REACT_ACT_ENVIRONMENT = true;

export interface Rendered {
	container: HTMLElement;
	unmount: () => void;
}

export async function render( element: ReactElement ): Promise< Rendered > {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	await act( async () => {
		root.render( element );
	} );

	return {
		container,
		unmount: () => {
			act( () => root.unmount() );
			container.remove();
		},
	};
}

export async function flush(): Promise< void > {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	} );
}

export async function click( element: Element | null ): Promise< void > {
	if ( element === null ) {
		throw new Error( 'Nothing to click.' );
	}
	await act( async () => {
		( element as HTMLElement ).click();
	} );
	await flush();
}

/**
 * Types into a React-controlled input or textarea.
 *
 * @param element The field.
 * @param value   New value.
 */
export async function type(
	element: Element | null,
	value: string
): Promise< void > {
	if ( ! (
		element instanceof HTMLInputElement ||
		element instanceof HTMLTextAreaElement
	) ) {
		throw new Error( 'Not a text field.' );
	}
	const prototype =
		element instanceof HTMLInputElement
			? HTMLInputElement.prototype
			: HTMLTextAreaElement.prototype;
	await act( async () => {
		Object.getOwnPropertyDescriptor( prototype, 'value' )?.set?.call(
			element,
			value
		);
		element.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
}

/**
 * A button's name: its `aria-label`, or else its text.
 *
 * @param element Button.
 */
function nameOf( element: HTMLElement ): string | undefined {
	return element.getAttribute( 'aria-label' ) ?? element.textContent?.trim();
}

/**
 * An editor section's tab, by its title as shown, such as "Payload" or "Destination (1)";
 * the summary below the title is not part of it.
 *
 * @param container Container.
 * @param title     Title.
 */
export function section(
	container: HTMLElement,
	title: string
): HTMLButtonElement | null {
	return (
		Array.from(
			container.querySelectorAll< HTMLButtonElement >( '[role="tab"]' )
		).find(
			( tab ) =>
				tab
					.querySelector( '.webhook-craft-section-title' )
					?.textContent?.trim() === title
		) ?? null
	);
}

export function button(
	container: HTMLElement,
	label: string
): HTMLButtonElement | null {
	return (
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( candidate ) => nameOf( candidate ) === label
		) ?? null
	);
}

export function field(
	container: HTMLElement,
	label: string
): HTMLInputElement | HTMLTextAreaElement | null {
	const found = Array.from( container.querySelectorAll( 'label' ) ).find(
		( candidate ) => candidate.textContent?.trim() === label
	);
	const id = found?.getAttribute( 'for' );
	const element = id ? container.ownerDocument.getElementById( id ) : null;
	return element instanceof HTMLInputElement ||
		element instanceof HTMLTextAreaElement
		? element
		: null;
}

export interface Sent {
	method: string;
	path: string;
	body: Record< string, unknown > | undefined;
	query: Query | undefined;
}

type Answer = unknown | ( ( sent: Sent ) => unknown );

/**
 * A client answering `METHOD path` keys from the table. An `ApiError` answer is thrown.
 *
 * @param answers Answers by `METHOD path`.
 */
export function fakeClient(
	answers: Record< string, Answer >
): Client & { sent: Sent[] } {
	const sent: Sent[] = [];
	const answer = ( entry: Sent ): Promise< ApiResponse > => {
		sent.push( entry );
		const key = `${ entry.method } ${ entry.path }`;
		if ( ! ( key in answers ) ) {
			return Promise.reject(
				new ApiError( 'test_unexpected_request', 500 )
			);
		}
		const value = answers[ key ];
		const result =
			typeof value === 'function'
				? ( value as ( sent: Sent ) => unknown )( entry )
				: value;
		// An answer may be a promise, to hold the response back until a test releases it.
		return Promise.resolve( result ).then( ( data ) =>
			data instanceof ApiError
				? Promise.reject( data )
				: { data, headers: {} as Headers, status: 200 }
		);
	};

	return {
		sent,
		get: ( path, query ) =>
			answer( { method: 'GET', path, body: undefined, query } ),
		send: ( method, path, body ) =>
			answer( { method, path, body, query: undefined } ),
	};
}

export const catalog = {
	schema_version: 1,
	triggers: [
		{
			id: 'wp.post.published',
			label: 'Post published',
			description: 'A post is published.',
			source: 'wp',
			options_schema: {
				type: 'object',
				properties: {
					post_types: {
						type: 'array',
						items: { type: 'string' },
						default: [ 'post' ],
					},
				},
			},
		},
	],
	methods: [ 'POST', 'PUT', 'PATCH', 'DELETE', 'GET' ],
	authentication_types: [ 'none', 'bearer', 'basic', 'api_key_header' ],
	limits: {
		max_attempts: 10,
		default_attempts: 5,
		min_timeout: 1,
		max_timeout: 30,
		default_timeout: 15,
		max_headers: 20,
	},
	samples: {
		'wp.post.published': {
			'synthetic.post.basic': 'Sample post (synthetic)',
		},
	},
};

export function flowSummary(
	overrides: Record< string, unknown > = {}
): Record< string, unknown > {
	return {
		id: 7,
		uuid: 'f-7',
		name: 'Order sync',
		enabled: false,
		has_draft: true,
		lock_version: 3,
		created_at: '2026-12-19T10:00:00Z',
		updated_at: '2026-12-19T10:00:00Z',
		active_revision: null,
		destination_host: null,
		deliveries: { recent_days: 7, counts: {}, last_at: null },
		...overrides,
	};
}

/**
 * A promise and its resolver, to hold a response back.
 */
export function deferred< T >(): {
	promise: Promise< T >;
	resolve: ( value: T ) => void;
} {
	let resolve: ( value: T ) => void = () => {};
	const promise = new Promise< T >( ( done ) => {
		resolve = done;
	} );
	return { promise, resolve };
}

/**
 * The select whose label reads exactly `label`.
 *
 * @param container Where to look.
 * @param label     Label text.
 */
export function select(
	container: HTMLElement,
	label: string
): HTMLSelectElement | null {
	const found = Array.from( container.querySelectorAll( 'label' ) ).find(
		( candidate ) => candidate.textContent?.trim() === label
	);
	const id = found?.getAttribute( 'for' );
	const element = id ? container.ownerDocument.getElementById( id ) : null;
	return element instanceof HTMLSelectElement ? element : null;
}

/**
 * Chooses an option of a React-controlled select.
 *
 * @param element The select.
 * @param value   Option value.
 */
export async function choose(
	element: HTMLSelectElement | null,
	value: string
): Promise< void > {
	if ( element === null ) {
		throw new Error( 'No such select.' );
	}
	if (
		! Array.from( element.options ).some(
			( option ) => option.value === value
		)
	) {
		throw new Error( `No option ${ value }.` );
	}
	await act( async () => {
		Object.getOwnPropertyDescriptor(
			HTMLSelectElement.prototype,
			'value'
		)?.set?.call( element, value );
		element.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
	await flush();
}

/**
 * The values of a select's options, in order.
 *
 * @param element The select.
 */
export function optionValues( element: HTMLSelectElement | null ): string[] {
	return element === null
		? []
		: Array.from( element.options ).map( ( option ) => option.value );
}

/**
 * The button whose accessible name (aria-label) is exactly `name`.
 *
 * @param container Where to look.
 * @param name      Accessible name.
 */
export function named(
	container: HTMLElement,
	name: string
): HTMLButtonElement | null {
	return (
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( candidate ) => candidate.getAttribute( 'aria-label' ) === name
		) ?? null
	);
}
