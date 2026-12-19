import { App } from '../src/App';
import { parseBoot } from '../src/boot';
import type { Capabilities } from '../src/boot';
import { catalog, fakeClient, flush, render } from './support';

const none: Capabilities = {
	manageFlows: false,
	manageCredentials: false,
	viewLogs: false,
	sendTests: false,
	replay: false,
	manageSettings: false,
	viewSensitive: false,
};

function boot( capabilities: Partial< Capabilities > ) {
	return {
		...parseBoot( {}, 'https://shop.example' ),
		capabilities: { ...none, ...capabilities },
	};
}

function tabs( container: HTMLElement ): string[] {
	return Array.from( container.querySelectorAll( '.nav-tab' ) ).map(
		( tab ) => tab.textContent ?? ''
	);
}

const client = () =>
	fakeClient( {
		'GET catalog': catalog,
		'GET flows': { items: [], total: 0, total_pages: 1 },
		'GET deliveries': { items: [], total: 0, total_pages: 1 },
		'GET credentials': { items: [], total: 0, total_pages: 1 },
	} );

describe( 'admin navigation', () => {
	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	it( 'offers every section to an administrator', async () => {
		const { container, unmount } = await render(
			<App
				boot={ boot( {
					manageFlows: true,
					viewLogs: true,
					manageCredentials: true,
					manageSettings: true,
				} ) }
				client={ client() }
			/>
		);
		await flush();
		expect( tabs( container ) ).toEqual( [
			'Flows',
			'Deliveries',
			'Credentials',
			'Status',
		] );
		unmount();
	} );

	it( 'opens the first allowed section when the address names one the user cannot open', async () => {
		window.history.replaceState(
			null,
			'',
			'/?page=webhook-craft&view=credentials'
		);
		const api = client();
		const { container, unmount } = await render(
			<App boot={ boot( { viewLogs: true } ) } client={ api } />
		);
		await flush();

		expect( tabs( container ) ).toEqual( [ 'Deliveries' ] );
		expect( container.querySelector( 'h1' )?.textContent ).toBe(
			'Deliveries'
		);
		expect( api.sent.map( ( sent ) => sent.path ).sort() ).toEqual( [
			'deliveries',
		] );
		unmount();
	} );

	it( 'says so when the user may use no section', async () => {
		const { container, unmount } = await render(
			<App boot={ boot( { replay: true } ) } client={ client() } />
		);
		await flush();
		expect( tabs( container ) ).toEqual( [] );
		expect( container.textContent ).toContain(
			'You are not allowed to use Webhook Craft.'
		);
		unmount();
	} );
} );
