/**
 * Screen routing inside the single admin page, through the `view` and `flow` query
 * parameters, so every screen has a URL and the browser's back button works.
 */

/**
 * WordPress dependencies
 */
import { useEffect, useState } from '@wordpress/element';

export type Route =
	{ view: 'flows' } | { view: 'flow'; id: number } | { view: 'status' };

export function parseRoute( search: string ): Route {
	const params = new URLSearchParams( search );
	const view = params.get( 'view' );
	if ( view === 'flow' ) {
		const raw = params.get( 'flow' ) ?? '';
		const id = Number( raw );
		if ( /^[1-9][0-9]{0,15}$/.test( raw ) && Number.isSafeInteger( id ) ) {
			return { view: 'flow', id };
		}
	}

	if ( view === 'status' ) {
		return { view: 'status' };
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
	if ( route.view !== 'flows' ) {
		params.set( 'view', route.view );
	}
	if ( route.view === 'flow' ) {
		params.set( 'flow', String( route.id ) );
	}

	return '?' + params.toString();
}

const CHANGE = 'webhook-craft-route';

export function navigate( route: Route ): void {
	const search = routeSearch( window.location.search, route );
	if ( search !== window.location.search ) {
		window.history.pushState( null, '', search );
	}
	window.dispatchEvent( new Event( CHANGE ) );
}

export function useRoute(): Route {
	const [ route, setRoute ] = useState< Route >( () =>
		parseRoute( window.location.search )
	);

	useEffect( () => {
		const update = () => setRoute( parseRoute( window.location.search ) );
		window.addEventListener( 'popstate', update );
		window.addEventListener( CHANGE, update );
		return () => {
			window.removeEventListener( 'popstate', update );
			window.removeEventListener( CHANGE, update );
		};
	}, [] );

	return route;
}
