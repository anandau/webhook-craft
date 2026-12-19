/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { App } from './App';
import { createClient } from './api/client';
import { parseBoot } from './boot';
import { setSiteTime } from './time';
import './style.css';

declare global {
	interface Window {
		webhookCraftBoot?: unknown;
	}
}

const ROOT_ID = 'webhook-craft-admin-root';

function mount(): void {
	const container = document.getElementById( ROOT_ID );
	if ( ! container ) {
		return;
	}

	const boot = parseBoot( window.webhookCraftBoot, window.location.origin );
	setSiteTime( boot.siteTime );
	const client = createClient( boot.restRoot, boot.nonce );
	createRoot( container ).render( <App boot={ boot } client={ client } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
