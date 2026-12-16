/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { App } from './App';
import { parseSystemStatus } from './boot';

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

	const status = parseSystemStatus( window.webhookCraftBoot );
	createRoot( container ).render( <App status={ status } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
