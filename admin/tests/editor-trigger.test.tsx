import { getCatalog } from '../src/api/flows';
import type { Catalog } from '../src/api/flows';
import { FlowEditor } from '../src/screens/FlowEditor';
import {
	button,
	catalog as rawCatalog,
	click,
	fakeClient,
	field,
	flowSummary,
	flush,
	render,
	section,
	type,
} from './support';

const capabilities = {
	manageFlows: true,
	manageCredentials: false,
	viewLogs: true,
	sendTests: true,
	replay: true,
	manageSettings: true,
	viewSensitive: false,
};

const DEFINITION =
	'{"schema_version":1,"trigger":{"id":"wp.post.published","options":{"post_types":["page"]}},"conditions":null,' +
	'"payload":{"kind":"object","entries":[{"key":"id","value":{"kind":"field","ref":"post.id"}}]},' +
	'"destination":{"url":"https://hooks.example.com/in","method":"POST","body_format":"json","headers":[],"query":[],"authentication":{"type":"none"},"timeout_seconds":15},' +
	'"delivery":{"max_attempts":3,"retry_mode":"safe_only","missing_value_policy":"error"}}';

async function catalogFixture(): Promise< Catalog > {
	return getCatalog(
		fakeClient( {
			'GET catalog': {
				...rawCatalog,
				triggers: [
					...rawCatalog.triggers,
					{
						id: 'woocommerce.order.paid',
						label: 'Order paid',
						description: 'An order is paid.',
						source: 'woocommerce',
						options_schema: { type: 'object', properties: {} },
					},
				],
			},
		} )
	);
}

function flow( overrides: Record< string, unknown > ) {
	return {
		...flowSummary( { has_draft: false, ...overrides } ),
		definition: DEFINITION,
		definition_source: 'active',
		issues: [],
	};
}

function picker(): HTMLElement | null {
	return document.body.querySelector( '.webhook-craft-trigger-picker' );
}

describe( 'trigger section', () => {
	it( 'shows the trigger as a card and changes it from a searchable dialog', async () => {
		const client = fakeClient( {
			'GET flows/7': flow( {
				active_revision: {
					id: 11,
					revision_no: 1,
					trigger_id: 'wp.post.published',
					created_at: '2026-12-20T10:00:00Z',
				},
				enabled: true,
			} ),
		} );
		const { container, unmount } = await render(
			<FlowEditor
				client={ client }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		const card = container.querySelector( '.webhook-craft-trigger-card' );
		expect( card?.textContent ).toContain( 'WordPress' );
		expect( card?.textContent ).toContain( 'Post published' );
		expect( card?.textContent ).toContain( 'A post is published.' );

		await click( button( container, 'Change trigger…' ) );
		const dialog = picker();
		expect( dialog ).not.toBeNull();
		// A live flow warns that the live version stays as it is until publishing.
		expect( dialog?.textContent ).toContain( 'This flow is live.' );
		expect(
			dialog
				?.querySelector( '[data-trigger-id="wp.post.published"]' )
				?.getAttribute( 'aria-current' )
		).toBe( 'true' );

		await type( field( document.body, 'Search triggers' ), 'paid' );
		expect(
			Array.from(
				picker()?.querySelectorAll( '[data-trigger-id]' ) ?? []
			).map( ( option ) => option.getAttribute( 'data-trigger-id' ) )
		).toEqual( [ 'woocommerce.order.paid' ] );

		await click(
			picker()?.querySelector(
				'[data-trigger-id="woocommerce.order.paid"]'
			) ?? null
		);
		expect( picker() ).toBeNull();
		expect(
			container.querySelector( '.webhook-craft-trigger-card' )
				?.textContent
		).toContain( 'Order paid' );
		expect( container.textContent ).toContain(
			'Trigger changed from Post published.'
		);
		expect( container.querySelector( '[role="tab"]' )?.textContent ).toBe(
			'Trigger Order paid'
		);

		// The new trigger starts with its own default options.
		await click( button( container, 'Save draft' ) );
		await flush();
		const saved = client.sent.find( ( each ) => each.method === 'PATCH' );
		expect( saved?.body ).toEqual( {
			lock_version: 3,
			definition: DEFINITION.replace(
				'{"id":"wp.post.published","options":{"post_types":["page"]}}',
				'{"id":"woocommerce.order.paid","options":{}}'
			),
		} );
		unmount();
	} );

	it( 'asks a new flow to choose its trigger, without the live warning', async () => {
		const { container, unmount } = await render(
			<FlowEditor
				client={ fakeClient( {
					'GET flows/7': {
						...flow( { has_draft: true } ),
						definition: DEFINITION.replace(
							'{"id":"wp.post.published","options":{"post_types":["page"]}}',
							'{"id":"","options":{}}'
						),
						definition_source: 'draft',
					},
				} ) }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();

		expect( container.textContent ).toContain( 'No trigger chosen' );
		await click( button( container, 'Choose a trigger…' ) );
		expect( picker()?.textContent ).not.toContain( 'This flow is live.' );
		expect( picker()?.textContent ).toContain( 'WordPress' );
		expect( picker()?.textContent ).toContain( 'WooCommerce' );
		await click(
			picker()?.querySelector(
				'[data-trigger-id="wp.post.published"]'
			) ?? null
		);
		expect( container.textContent ).not.toContain( 'Trigger changed' );
		expect(
			container.querySelector( '.webhook-craft-trigger-card' )
				?.textContent
		).toContain( 'Post published' );
		unmount();
	} );
} );

describe( 'conditions section', () => {
	const GROUP =
		'{"kind":"group","mode":"any","children":[' +
		'{"kind":"rule","left":{"kind":"field","ref":"post.title"},"operator":"equals","right":{"kind":"literal","value":"Hello"}},' +
		'{"kind":"group","mode":"all","children":[{"kind":"rule","left":{"kind":"field","ref":"post.id"},"operator":"equals","right":{"kind":"literal","value":3}}]}]}';
	const WITH_RULES = DEFINITION.replace(
		'"conditions":null',
		`"conditions":${ GROUP }`
	);

	function radio( value: string ): HTMLInputElement | null {
		return document.body.querySelector< HTMLInputElement >(
			`input[type="radio"][value="${ value }"]`
		);
	}

	async function editor() {
		const rendered = await render(
			<FlowEditor
				client={ fakeClient( {
					'GET flows/7': {
						...flow( { has_draft: true } ),
						definition: WITH_RULES,
						definition_source: 'draft',
					},
				} ) }
				catalog={ await catalogFixture() }
				capabilities={ capabilities }
				id={ 7 }
			/>
		);
		await flush();
		await click( section( rendered.container, 'Conditions' ) );
		return rendered;
	}

	// The screen matches the loaded definition exactly when nothing is unsaved.
	function unchanged( container: HTMLElement ): boolean {
		return (
			! ( container.textContent ?? '' ).includes( 'Unsaved changes' ) &&
			button( container, 'Save draft' )?.disabled === true
		);
	}

	it( 'brings back the exact rules after leaving the section with every event chosen', async () => {
		const { container, unmount } = await editor();
		expect( unchanged( container ) ).toBe( true );
		await click( radio( 'every' ) );
		expect( unchanged( container ) ).toBe( false );
		await click( section( container, 'Payload' ) );
		await click( section( container, 'Conditions' ) );
		expect( radio( 'every' )?.checked ).toBe( true );
		await click( radio( 'match' ) );

		expect( unchanged( container ) ).toBe( true );
		expect( section( container, 'Conditions' )?.textContent ).toBe(
			'Conditions 2 conditions, any can match'
		);
		unmount();
	} );

	it( 'brings back the exact rules after looking at the JSON without editing it', async () => {
		const { container, unmount } = await editor();
		await click( radio( 'every' ) );
		await click( button( container, 'Edit as JSON' ) );
		await click( button( container, 'Use the visual builder' ) );
		expect( unchanged( container ) ).toBe( false );
		await click( radio( 'match' ) );

		expect( unchanged( container ) ).toBe( true );
		unmount();
	} );
} );
