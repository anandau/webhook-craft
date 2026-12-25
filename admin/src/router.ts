/**
 * Screen routing inside the single admin page, through the `view` and `flow` query
 * parameters, so every screen has a URL and the browser's back button works.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

export type Route =
	| { view: 'flows' }
	| { view: 'new'; trigger?: string }
	| { view: 'flow'; id: number; test?: boolean }
	| { view: 'deliveries'; flow?: number; status?: string }
	| { view: 'delivery'; id: number }
	| { view: 'credentials' }
	| { view: 'status' };

/**
 * A positive safe integer from a query parameter, or null.
 *
 * @param raw Parameter value.
 */
function idOf( raw: string | null ): number | null {
	if ( raw === null || ! /^[1-9][0-9]{0,15}$/.test( raw ) ) {
		return null;
	}

	const id = Number( raw );
	return Number.isSafeInteger( id ) ? id : null;
}

export function parseRoute( search: string ): Route {
	const params = new URLSearchParams( search );
	const view = params.get( 'view' );
	if ( view === 'new' ) {
		const trigger = params.get( 'trigger' );
		return trigger !== null && /^[a-z0-9_.-]{1,100}$/.test( trigger )
			? { view: 'new', trigger }
			: { view: 'new' };
	}

	if ( view === 'flow' ) {
		const id = idOf( params.get( 'flow' ) );
		if ( id !== null && params.get( 'test' ) === '1' ) {
			return { view: 'flow', id, test: true };
		}
		if ( id !== null ) {
			return { view: 'flow', id };
		}
	}

	if ( view === 'delivery' ) {
		const id = idOf( params.get( 'delivery' ) );
		return id === null ? { view: 'deliveries' } : { view: 'delivery', id };
	}

	if ( view === 'deliveries' ) {
		const flow = idOf( params.get( 'flow' ) );
		const state = params.get( 'state' );
		const route: Route = { view: 'deliveries' };
		if ( flow !== null ) {
			route.flow = flow;
		}
		// Only a plain state code; the list checks it against the known states.
		if ( state !== null && /^[a-z_]{1,32}$/.test( state ) ) {
			route.status = state;
		}
		return route;
	}

	if ( view === 'status' || view === 'credentials' ) {
		return { view };
	}

	return { view: 'flows' };
}

/**
 * The query string of a route on the current page, keeping the other parameters (such as
 * `page=webhook-craft`).
 *
 * @param search Current query string.
 * @param route  Route.
 */
export function routeSearch( search: string, route: Route ): string {
	const params = new URLSearchParams( search );
	params.delete( 'view' );
	params.delete( 'flow' );
	params.delete( 'delivery' );
	params.delete( 'state' );
	params.delete( 'trigger' );
	params.delete( 'test' );
	if ( route.view !== 'flows' ) {
		params.set( 'view', route.view );
	}
	if ( route.view === 'new' && route.trigger !== undefined ) {
		params.set( 'trigger', route.trigger );
	}
	if ( route.view === 'flow' ) {
		params.set( 'flow', String( route.id ) );
		if ( route.test === true ) {
			params.set( 'test', '1' );
		}
	}
	if ( route.view === 'deliveries' && route.flow !== undefined ) {
		params.set( 'flow', String( route.flow ) );
	}
	if ( route.view === 'deliveries' && route.status !== undefined ) {
		params.set( 'state', route.status );
	}
	if ( route.view === 'delivery' ) {
		params.set( 'delivery', String( route.id ) );
	}

	return '?' + params.toString();
}

const CHANGE = 'webhook-craft-route';

/**
 * The query string of the route on screen, to return to when leaving is refused.
 */
let committed = typeof window === 'undefined' ? '' : window.location.search;

/**
 * Asked before the route changes; returns true to keep the current screen.
 */
let blocker: ( ( route: Route ) => boolean ) | null = null;

/**
 * Shows another screen. A screen with unsaved changes may hold the change back, unless
 * `force` is set (after the user chose to discard them).
 *
 * @param route         Route.
 * @param options       Options.
 * @param options.force Whether to ignore a leave guard.
 */
export function navigate( route: Route, { force = false } = {} ): void {
	if ( ! force && blocker !== null && blocker( route ) ) {
		return;
	}

	const search = routeSearch( window.location.search, route );
	if ( search !== window.location.search ) {
		window.history.pushState( null, '', search );
	}
	committed = window.location.search;
	window.dispatchEvent( new Event( CHANGE ) );
}

export function useRoute(): Route {
	const [ route, setRoute ] = useState< Route >( () =>
		parseRoute( window.location.search )
	);

	useEffect( () => {
		committed = window.location.search;
		const update = () => setRoute( parseRoute( window.location.search ) );
		const back = () => {
			const next = parseRoute( window.location.search );
			if ( blocker !== null && blocker( next ) ) {
				// The browser already moved; put the screen's address back while the user decides.
				window.history.pushState(
					null,
					'',
					window.location.pathname + committed
				);
				return;
			}
			committed = window.location.search;
			update();
		};
		window.addEventListener( 'popstate', back );
		window.addEventListener( CHANGE, update );
		return () => {
			window.removeEventListener( 'popstate', back );
			window.removeEventListener( CHANGE, update );
		};
	}, [] );

	return route;
}

/**
 * Holds back leaving the screen, by the app's links or the browser's back and forward
 * buttons, while `active`. The route asked for waits in `pending` until the user stays or
 * leaves.
 *
 * @param active Whether there are unsaved changes.
 */
export function useLeaveGuard( active: boolean ): {
	pending: Route | null;
	stay: () => void;
	leave: () => void;
} {
	const [ pending, setPending ] = useState< Route | null >( null );

	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}

		const block = ( route: Route ) => {
			setPending( route );
			return true;
		};
		blocker = block;
		return () => {
			if ( blocker === block ) {
				blocker = null;
			}
		};
	}, [ active ] );

	return {
		pending,
		stay: () => setPending( null ),
		leave: () => {
			setPending( null );
			if ( pending !== null ) {
				navigate( pending, { force: true } );
			}
		},
	};
}
