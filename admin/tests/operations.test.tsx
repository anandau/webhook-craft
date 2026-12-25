import { ApiError } from '../src/api/client';
import { Credentials } from '../src/screens/Credentials';
import {
	AgentControls,
	AiControls,
	DataControls,
	HealthPanel,
	SendingControls,
} from '../src/screens/Settings';
import { parseHealth } from '../src/api/operations';
import {
	button,
	choose,
	click,
	fakeClient,
	field,
	flush,
	named,
	render,
	select,
	type,
} from './support';

function credential( overrides: Record< string, unknown > = {} ) {
	return {
		id: 3,
		uuid: 'c-3',
		name: 'Receiver token',
		type: 'bearer',
		header: null,
		active: true,
		created_at: '2026-12-19T10:00:00Z',
		updated_at: '2026-12-19T10:00:00Z',
		revoked_at: null,
		references: 2,
		...overrides,
	};
}

function page( items: unknown[] ) {
	return { items, total: items.length, total_pages: 1 };
}

describe( 'credentials', () => {
	it( 'lists credentials with type, use and status, and filters by status', async () => {
		const client = fakeClient( {
			'GET credentials': ( sent: {
				query?: Record< string, unknown >;
			} ) =>
				sent.query?.status === 'revoked'
					? page( [
							credential( {
								id: 4,
								name: 'Old key',
								active: false,
								revoked_at: '2026-12-18T10:00:00Z',
							} ),
						] )
					: page( [
							credential(),
							credential( {
								id: 5,
								name: 'Partner key',
								type: 'api_key_header',
								header: 'X-API-Key',
								references: null,
							} ),
						] ),
		} );
		const { container, unmount } = await render(
			<Credentials client={ client } />
		);
		await flush();

		const text = container.textContent ?? '';
		expect( text ).toContain( 'Receiver token' );
		expect( text ).toContain( 'Bearer token' );
		expect( text ).toContain( '2 enabled flows' );
		expect( text ).toContain( 'API key in a header · X-API-Key' );
		expect( text ).toContain( 'Unknown' );

		await choose( select( container, 'Show' ), 'revoked' );
		expect( client.sent[ client.sent.length - 1 ]?.query ).toMatchObject( {
			status: 'revoked',
			page: 1,
		} );
		expect( container.textContent ).toContain( 'Old key' );
		expect( named( container, 'Revoke Old key' ) ).toBeNull();
		unmount();
	} );

	it( 'adds a credential with a write-only secret that is never shown again', async () => {
		const client = fakeClient( {
			'GET credentials': page( [] ),
			'POST credentials': credential( {
				id: 9,
				name: 'Partner key',
				type: 'api_key_header',
				header: 'X-API-Key',
				references: 0,
			} ),
		} );
		const { container, unmount } = await render(
			<Credentials client={ client } />
		);
		await flush();
		expect( container.textContent ).toContain( 'No credentials yet.' );

		await click( button( container, 'Add credential' ) );
		const add = () =>
			Array.from(
				document.querySelectorAll( '.components-modal__frame button' )
			).find(
				( candidate ) =>
					candidate.textContent?.trim() === 'Add credential'
			) as HTMLButtonElement;
		expect( add().getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		await type( field( document.body, 'Name' ), 'Partner key' );
		await choose( select( document.body, 'Type' ), 'api_key_header' );
		await type( field( document.body, 'Header name' ), 'X-API-Key' );
		const secret = field( document.body, 'Key' );
		expect( secret?.getAttribute( 'type' ) ).toBe( 'password' );
		await type( secret, 'sk_live_secret_value' );
		await click( add() );

		const posted = client.sent.find( ( sent ) => sent.method === 'POST' );
		expect( posted?.body ).toEqual( {
			name: 'Partner key',
			type: 'api_key_header',
			secret: { value: 'sk_live_secret_value' },
			public_config: { header: 'X-API-Key' },
		} );
		expect( document.body.textContent ).not.toContain(
			'sk_live_secret_value'
		);
		expect(
			Array.from( document.querySelectorAll( 'input' ) ).some(
				( input ) => input.value === 'sk_live_secret_value'
			)
		).toBe( false );
		expect( container.textContent ).toContain(
			'Credential "Partner key" added.'
		);
		unmount();
	} );

	it( 'keeps the dialog open with the reason when a secret is refused', async () => {
		const client = fakeClient( {
			'GET credentials': page( [ credential() ] ),
			'PATCH credentials/3': new ApiError(
				'webhook_craft_credential_secret_invalid',
				400
			),
		} );
		const { container, unmount } = await render(
			<Credentials client={ client } />
		);
		await flush();
		await click( named( container, 'Replace secret for Receiver token' ) );
		await type( field( document.body, 'Token' ), ' spaced ' );
		await click(
			button(
				document.querySelector(
					'.components-modal__frame'
				) as HTMLElement,
				'Replace secret'
			)
		);

		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { secret: { token: ' spaced ' } } );
		expect( document.body.textContent ).toContain(
			'A secret value was not accepted.'
		);
		expect( field( document.body, 'Token' ) ).not.toBeNull();
		unmount();
	} );

	it( 'revokes after a confirmation that names the flows using it, and reports the blocked deliveries', async () => {
		const client = fakeClient( {
			'GET credentials': page( [ credential() ] ),
			'DELETE credentials/3': {
				...credential( { active: false } ),
				blocked_deliveries: 4,
			},
		} );
		const { container, unmount } = await render(
			<Credentials client={ client } />
		);
		await flush();
		await click( named( container, 'Revoke Receiver token' ) );
		expect( document.body.textContent ).toContain(
			'2 enabled flows use it.'
		);
		await click( button( document.body, 'Keep it' ) );
		expect( client.sent.some( ( sent ) => sent.method === 'DELETE' ) ).toBe(
			false
		);

		await click( named( container, 'Revoke Receiver token' ) );
		const dialog = document.querySelector(
			'.components-modal__frame'
		) as HTMLElement;
		await click( button( dialog, 'Revoke' ) );
		expect(
			client.sent.find( ( sent ) => sent.method === 'DELETE' )?.path
		).toBe( 'credentials/3' );
		expect( container.textContent ).toContain(
			'Credential revoked. 4 waiting deliveries were blocked.'
		);
		unmount();
	} );
} );

function settings( overrides: Record< string, unknown > = {} ) {
	return {
		paused: false,
		resume_required: false,
		origin: {
			recorded: 'https://shop.example',
			current: 'https://shop.example',
			matches: true,
		},
		// The server sends null when sending is allowed.
		send_gate: null,
		waiting: 0,
		...overrides,
	};
}

describe( 'sending controls', () => {
	it( 'pauses without a choice, since nothing is released', async () => {
		const client = fakeClient( {
			'GET settings': settings(),
			'PATCH settings': settings( {
				paused: true,
				send_gate: 'webhook_craft_paused',
			} ),
		} );
		const { container, unmount } = await render(
			<SendingControls client={ client } />
		);
		await flush();
		expect( container.textContent ).toContain( 'Outbound deliveryOn' );

		await click( button( container, 'Pause sending' ) );
		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { paused: true } );
		expect( container.textContent ).toContain(
			'Held: an administrator paused sending'
		);
		expect( button( container, 'Resume sending…' ) ).not.toBeNull();
		unmount();
	} );

	it( 'resumes only with a choice for the deliveries that waited', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				paused: true,
				send_gate: 'webhook_craft_paused',
				waiting: 3,
			} ),
			'PATCH settings': settings( { waiting: 0 } ),
		} );
		const { container, unmount } = await render(
			<SendingControls client={ client } />
		);
		await flush();
		await click( button( container, 'Resume sending…' ) );

		expect( document.body.textContent ).toContain(
			'3 deliveries are waiting. What should happen to them?'
		);
		const confirm = button( document.body, 'Confirm' );
		expect( confirm?.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		await click( confirm );
		expect( client.sent.some( ( sent ) => sent.method === 'PATCH' ) ).toBe(
			false
		);

		await click(
			field(
				document.body,
				'Cancel them (they are not sent; this cannot be undone)'
			)
		);
		await click( button( document.body, 'Confirm' ) );
		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { paused: false, waiting: 'cancel' } );
		expect( container.textContent ).toContain(
			'The waiting deliveries were cancelled.'
		);
		unmount();
	} );

	it( 'asks again when deliveries started waiting after the screen was read', async () => {
		let reads = 0;
		const client = fakeClient( {
			'GET settings': () => {
				reads++;
				return reads === 1
					? settings( { resume_required: true, waiting: 0 } )
					: settings( { resume_required: true, waiting: 2 } );
			},
			'PATCH settings': new ApiError(
				'webhook_craft_waiting_choice_required',
				409
			),
		} );
		const { container, unmount } = await render(
			<SendingControls client={ client } />
		);
		await flush();
		await click( button( container, 'Resume after reactivation…' ) );
		expect( document.body.textContent ).toContain(
			'No deliveries are waiting.'
		);
		await click( button( document.body, 'Confirm' ) );

		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { acknowledge_resume: true } );
		expect( container.textContent ).toContain(
			'Deliveries are waiting. Choose whether to send or cancel them.'
		);
		expect( document.body.textContent ).toContain(
			'2 deliveries are waiting.'
		);
		unmount();
	} );

	it( 'warns that a copied site must not record its address', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				origin: {
					recorded: 'https://shop.example',
					current: 'https://staging.shop.example',
					matches: false,
				},
				send_gate: 'webhook_craft_origin_mismatch',
			} ),
			'PATCH settings': settings(),
		} );
		const { container, unmount } = await render(
			<SendingControls client={ client } />
		);
		await flush();
		expect( container.textContent ).toContain(
			'https://shop.example (this site is now https://staging.shop.example)'
		);

		await click( button( container, 'Record this site address…' ) );
		expect( document.body.textContent ).toContain(
			'If it is a copy (staging, a clone or a backup restore), do not record it'
		);
		await click( button( document.body, 'Confirm' ) );
		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { record_origin: true } );
		unmount();
	} );
} );

describe( 'data settings', () => {
	it( 'shows the retention and the uninstall choice, and saves both without sending anything else', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				retention_days: 30,
				delete_data_on_uninstall: false,
			} ),
			'PATCH settings': settings( {
				retention_days: 14,
				delete_data_on_uninstall: true,
			} ),
		} );
		const { container, unmount } = await render(
			<DataControls client={ client } />
		);
		await flush();

		const days = field( container, 'Keep finished deliveries for (days)' );
		expect( days?.value ).toBe( '30' );
		expect( container.textContent ).toContain(
			'no longer recognised as a duplicate'
		);
		expect(
			button( container, 'Save data settings' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );

		await type( days, '91' );
		expect( container.textContent ).toContain(
			'Enter a whole number of days from 1 to 90.'
		);
		expect(
			button( container, 'Save data settings' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );

		await type( days, '14' );
		await click(
			field(
				container,
				'Delete all Webhook Craft data when the plugin is uninstalled'
			)
		);
		await click( button( container, 'Save data settings' ) );

		expect(
			client.sent.filter( ( sent ) => sent.method === 'PATCH' )
		).toHaveLength( 1 );
		expect(
			client.sent.find( ( sent ) => sent.method === 'PATCH' )?.body
		).toEqual( { retention_days: 14, delete_data_on_uninstall: true } );
		expect( container.textContent ).toContain( 'Data settings saved.' );
		unmount();
	} );

	it( 'reads a missing retention as the default', () => {
		expect( parseHealth( {} ).retention ).toEqual( {
			days: 30,
			lastRunAt: null,
			lastPurged: 0,
			waitingExpired: null,
			lastExpiredAt: null,
			tooLarge: 0,
		} );
	} );
} );

describe( 'health', () => {
	it( 'shows each part in words, and unknown for a part that could not be read', async () => {
		const client = fakeClient( {
			'GET health': {
				schema: 'current',
				master_key: { current: 'ready', previous: 'missing' },
				reencryption: 0,
				send_gate: 'webhook_craft_not_production',
				queue: { waiting: null, oldest_waiting_at: null },
				scheduler: {
					available: true,
					watchdog_scheduled: true,
					wp_cron_disabled: false,
				},
				dispatch: {
					failures: 2,
					last_code: 'webhook_craft_database_error',
					last_at: '2026-12-19T10:00:00Z',
				},
				retention: {
					days: 30,
					last_run_at: '2026-12-19T10:00:00Z',
					last_purged: 12,
					waiting_expired: 3,
					last_expired_at: '2026-12-19T10:00:00Z',
					too_large: 2,
				},
				converters: { phone: false },
				integrations: {
					woocommerce: {
						version: '8.9.1',
						unavailable: 'webhook_craft_woocommerce_unsupported',
					},
				},
				environment: 'staging',
			},
		} );
		const { container, unmount } = await render(
			<HealthPanel client={ client } />
		);
		await flush();

		const text = container.textContent ?? '';
		expect( text ).toContain( 'Database schemaUp to date' );
		expect( text ).toContain( 'Master keyConfigured' );
		expect( text ).toContain( 'None (no rotation in progress)' );
		expect( text ).toContain(
			'Held: the environment type is not production'
		);
		expect( text ).toContain( 'Waiting deliveriesUnknown' );
		expect( text ).toContain( '2 (last: webhook_craft_database_error' );
		expect( text ).toContain( 'Environment typestaging' );
		expect( text ).toContain( '30 days (last run ' );
		expect( text ).toContain( ', 12 purged)' );
		expect( text ).toContain(
			'3 cancelled after waiting 7 days, in the last 30 days'
		);
		expect( text ).toContain( '2 deliveries with more than 500 replays' );
		expect( text ).toContain(
			'Phone formattingNot available: PHP on this server has neither the mbstring nor the iconv extension'
		);
		expect( text ).toContain(
			'WooCommerceVersion 8.9.1 is older than 9.0: order triggers are unavailable'
		);
		unmount();
	} );

	it( 'warns about overdue deliveries and recent failures', async () => {
		const client = fakeClient( {
			'GET health': {
				queue: {
					waiting: 4,
					oldest_waiting_at: null,
					overdue: 4,
					problems_last_day: 2,
				},
				scheduler: {
					available: true,
					watchdog_scheduled: true,
					wp_cron_disabled: true,
				},
			},
		} );
		const { container, unmount } = await render(
			<HealthPanel client={ client } />
		);
		await flush();

		const text = container.textContent ?? '';
		expect( text ).toContain(
			'4 deliveries have been due for more than 15 minutes but have not been sent.'
		);
		expect( text ).toContain( 'WP-Cron is disabled on this site' );
		expect( text ).toContain(
			'2 deliveries failed or ended uncertain in the last 24 hours.'
		);
		expect( text ).toContain( 'Overdue deliveries4' );
		expect( button( container, 'Show failed deliveries' ) ).not.toBeNull();
		unmount();
	} );

	it( 'reads missing queue facts as unknown', () => {
		expect( parseHealth( {} ).queue ).toEqual( {
			waiting: null,
			oldestWaitingAt: null,
			overdue: null,
			problemsLastDay: null,
		} );
	} );

	it( 'shows phone formatting as available, or unknown when not reported', () => {
		expect(
			parseHealth( { converters: { phone: true } } ).phoneFormatting
		).toBe( true );
		expect( parseHealth( {} ).phoneFormatting ).toBeNull();
		expect( parseHealth( {} ).woocommerce ).toEqual( {
			version: null,
			unavailable: null,
		} );
		expect(
			parseHealth( { converters: { phone: 'yes' } } ).phoneFormatting
		).toBeNull();
	} );

	it( 'reads the agent calls of the last day, or unknown', () => {
		expect(
			parseHealth( {
				agents: {
					available: true,
					last_day: { calls: 12, refused: 2 },
				},
			} ).agents
		).toEqual( { available: true, lastDay: { calls: 12, refused: 2 } } );
		expect( parseHealth( {} ).agents ).toEqual( {
			available: false,
			lastDay: null,
		} );
	} );
} );

describe( 'status page', () => {
	it( 'reads the settings once for all the cards that show them', async () => {
		const client = fakeClient( { 'GET settings': settings() } );
		const { unmount } = await render(
			<>
				<SendingControls client={ client } />
				<DataControls client={ client } />
				<AgentControls client={ client } />
			</>
		);
		await flush();
		expect(
			client.sent.filter(
				( sent ) => sent.method === 'GET' && sent.path === 'settings'
			)
		).toHaveLength( 1 );
		unmount();
	} );
} );

describe( 'agent access', () => {
	it( 'is off by default and saves only the switch, sending nothing else', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				agent_access: { available: true, discovery: false },
			} ),
			'PATCH settings': settings( {
				agent_access: { available: true, discovery: true },
			} ),
		} );
		const { container, unmount } = await render(
			<AgentControls client={ client } />
		);
		await flush();

		const toggle = field(
			container,
			'Discovery and synthetic preview tools'
		) as HTMLInputElement | null;
		expect( toggle?.checked ).toBe( false );
		expect( container.textContent ).toContain(
			'No tool can send a webhook'
		);
		expect( container.textContent ).not.toContain( 'need WordPress 6.9' );
		expect(
			button( container, 'Save agent access' )?.getAttribute(
				'aria-disabled'
			)
		).toBe( 'true' );

		await click( toggle );
		await click( button( container, 'Save agent access' ) );

		const patches = client.sent.filter(
			( sent ) => sent.method === 'PATCH'
		);
		expect( patches ).toHaveLength( 1 );
		expect( patches[ 0 ]?.body ).toEqual( {
			agent_access: {
				discovery: true,
				read: false,
				drafts: false,
				logs: false,
				mcp: false,
			},
		} );
		expect( container.textContent ).toContain( 'Agent access saved.' );
		unmount();
	} );

	it( 'shows each group with its own switch, all off by default', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				agent_access: { available: true },
			} ),
			'PATCH settings': settings( {
				agent_access: { available: true, drafts: true },
			} ),
		} );
		const { container, unmount } = await render(
			<AgentControls client={ client } />
		);
		await flush();

		const labels = [
			'Discovery and synthetic preview tools',
			'Read flows',
			'Write drafts',
			'Delivery logs',
			'Also offer to MCP clients',
		];
		for ( const label of labels ) {
			const toggle = field( container, label ) as HTMLInputElement | null;
			expect( toggle?.checked ).toBe( false );
		}
		expect( container.textContent ).toContain(
			'An agent cannot set a destination, publish, enable or send'
		);

		await click( field( container, 'Write drafts' ) );
		await click( button( container, 'Save agent access' ) );

		const patches = client.sent.filter(
			( sent ) => sent.method === 'PATCH'
		);
		expect( patches[ 0 ]?.body ).toEqual( {
			agent_access: {
				discovery: false,
				read: false,
				drafts: true,
				logs: false,
				mcp: false,
			},
		} );
		expect(
			( field( container, 'Write drafts' ) as HTMLInputElement | null )
				?.checked
		).toBe( true );
		expect(
			( field( container, 'Read flows' ) as HTMLInputElement | null )
				?.checked
		).toBe( false );
		unmount();
	} );

	it( 'saves the MCP switch on its own and says drafts are never offered', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				agent_access: { available: true, discovery: true },
			} ),
			'PATCH settings': settings( {
				agent_access: { available: true, discovery: true, mcp: true },
			} ),
		} );
		const { container, unmount } = await render(
			<AgentControls client={ client } />
		);
		await flush();

		const mcp = field(
			container,
			'Also offer to MCP clients'
		) as HTMLInputElement | null;
		expect( mcp?.checked ).toBe( false );
		expect( container.textContent ).toContain(
			'Write drafts is never offered to MCP.'
		);

		await click( mcp );
		await click( button( container, 'Save agent access' ) );

		const patches = client.sent.filter(
			( sent ) => sent.method === 'PATCH'
		);
		expect( patches ).toHaveLength( 1 );
		expect( patches[ 0 ]?.body ).toEqual( {
			agent_access: {
				discovery: true,
				read: false,
				drafts: false,
				logs: false,
				mcp: true,
			},
		} );
		expect(
			(
				field(
					container,
					'Also offer to MCP clients'
				) as HTMLInputElement | null
			 )?.checked
		).toBe( true );
		unmount();
	} );

	it( 'says when WordPress has no Abilities API', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				agent_access: { available: false, discovery: false },
			} ),
		} );
		const { container, unmount } = await render(
			<AgentControls client={ client } />
		);
		await flush();

		expect( container.textContent ).toContain(
			'Agent tools need WordPress 6.9 or later.'
		);
		unmount();
	} );
} );

describe( 'AI assistant', () => {
	it( 'explains why it is unavailable and offers no switch', async () => {
		for ( const [ state, text ] of [
			[ 'unsupported_wordpress', 'needs WordPress 7.0 or later' ],
			[ 'disabled_by_site', 'turned off for this whole site' ],
			[ 'no_provider', 'No AI provider is set up' ],
		] ) {
			const client = fakeClient( {
				'GET settings': settings( {
					ai_assistant: { enabled: false, state, providers: [] },
				} ),
			} );
			const { container, unmount } = await render(
				<AiControls client={ client } />
			);
			await flush();

			expect( container.textContent ).toContain( text );
			expect(
				field( container, 'Let administrators use the AI assistant' )
			).toBeNull();
			unmount();
		}
	} );

	it( 'is off by default, names the provider and saves only the switch', async () => {
		const providers = [ { id: 'anthropic', name: 'Anthropic' } ];
		const client = fakeClient( {
			'GET settings': settings( {
				ai_assistant: {
					enabled: false,
					state: 'switched_off',
					providers,
				},
			} ),
			'PATCH settings': settings( {
				ai_assistant: { enabled: true, state: 'ready', providers },
			} ),
		} );
		const { container, unmount } = await render(
			<AiControls client={ client } />
		);
		await flush();

		expect( container.textContent ).toContain( 'Off. Provider set up' );
		expect( container.textContent ).toContain( 'Anthropic' );
		expect( container.textContent ).toContain(
			'The plugin adds no orders, customers'
		);
		const toggle = field(
			container,
			'Let administrators use the AI assistant'
		) as HTMLInputElement | null;
		expect( toggle?.checked ).toBe( false );

		await click( toggle );
		await click( button( container, 'Save AI assistant' ) );

		const patches = client.sent.filter(
			( sent ) => sent.method === 'PATCH'
		);
		expect( patches ).toHaveLength( 1 );
		expect( patches[ 0 ]?.body ).toEqual( { ai_assistant: true } );
		expect( container.textContent ).toContain( 'On. Requests go to' );
		unmount();
	} );

	it( 'reads an unknown or missing state as unsupported', async () => {
		const client = fakeClient( {
			'GET settings': settings( {
				ai_assistant: { state: 'something_new' },
			} ),
		} );
		const { container, unmount } = await render(
			<AiControls client={ client } />
		);
		await flush();

		expect( container.textContent ).toContain(
			'needs WordPress 7.0 or later'
		);
		unmount();
	} );
} );
