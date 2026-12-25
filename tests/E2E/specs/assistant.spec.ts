/**
 * The AI assistant (Phase 7B), with the site's in-memory test provider (tests/E2E/ai-provider.php),
 * which never makes a request: absent until ready, Create with AI, Ask AI on a field, a changed
 * draft, and a failed answer. WordPress before 7.0 has no AI Client: there, only the absence is
 * checked.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';

import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';

import { app, expectAccessible, open } from '../support';

interface FlowDetail {
	id: number;
	name: string;
	enabled: boolean;
	lock_version: number;
	has_draft: boolean;
	active_revision: unknown;
	definition: string | null;
}

async function aiState( page: Page ): Promise< string | null > {
	return page.evaluate(
		() =>
			(
				window as unknown as {
					webhookCraftBoot?: {
						aiAssistant?: { state?: string } | null;
					};
				}
			 ).webhookCraftBoot?.aiAssistant?.state ?? null
	);
}

async function switchAssistant(
	requestUtils: RequestUtils,
	on: boolean
): Promise< void > {
	await requestUtils.rest( {
		method: 'PATCH',
		path: '/webhook-craft/v1/settings',
		data: { ai_assistant: on },
	} );
}

async function flow( requestUtils: RequestUtils, id: number ) {
	return requestUtils.rest< FlowDetail >( {
		path: `/webhook-craft/v1/flows/${ id }`,
	} );
}

async function deliveryCount( requestUtils: RequestUtils ): Promise< number > {
	const page = await requestUtils.rest< { total: number } >( {
		path: '/webhook-craft/v1/deliveries',
		params: { per_page: 1, kind: 'all' },
	} );
	return page.total;
}

/**
 * A disabled draft flow for published posts, made through the REST route.
 *
 * @param requestUtils Request utilities.
 * @param name         Flow name.
 */
async function draftFlow(
	requestUtils: RequestUtils,
	name: string
): Promise< FlowDetail > {
	const definition = readFileSync(
		path.join(
			process.cwd(),
			'tests/Fixtures/flows/post-published.v1.json'
		),
		'utf8'
	);
	return requestUtils.rest< FlowDetail >( {
		method: 'POST',
		path: '/webhook-craft/v1/flows',
		data: { name, definition },
	} );
}

test.describe( 'AI assistant', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await switchAssistant( requestUtils, false );
	} );

	test( 'is not offered until it is ready', async ( {
		page,
		requestUtils,
	} ) => {
		await open( page );
		await expect(
			page.getByRole( 'button', { name: 'Add flow', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Create with AI' } )
		).toHaveCount( 0 );

		const state = await aiState( page );
		test.skip(
			state === 'unsupported_wordpress',
			'The WordPress AI Client arrives in WordPress 7.0.'
		);
		expect( state ).toBe( 'switched_off' );

		// Switched on in the AI assistant card, the button appears without reloading.
		await open( page, 'view=status' );
		await expect( app( page ) ).toContainText(
			'Webhook Craft test provider'
		);
		await page
			.getByLabel( 'Let administrators use the AI assistant' )
			.check();
		await page.getByRole( 'button', { name: 'Save AI assistant' } ).click();
		await expect(
			app( page ).getByText( 'AI assistant setting saved.' )
		).toBeVisible();
		await app( page )
			.getByRole( 'link', { name: 'Flows', exact: true } )
			.click();
		await expect(
			page.getByRole( 'button', { name: 'Create with AI' } )
		).toBeVisible();
		await switchAssistant( requestUtils, false );
	} );

	test( 'creates a disabled draft flow from a description, never with the model’s destination', async ( {
		page,
		requestUtils,
	} ) => {
		await open( page );
		test.skip(
			( await aiState( page ) ) === 'unsupported_wordpress',
			'The WordPress AI Client arrives in WordPress 7.0.'
		);
		await switchAssistant( requestUtils, true );
		const deliveries = await deliveryCount( requestUtils );
		await open( page );

		await page.getByRole( 'button', { name: 'Create with AI' } ).click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Create a flow with AI',
		} );
		await expect( dialog ).toContainText(
			'are sent to Webhook Craft test provider, which may charge for it'
		);
		await expectAccessible( page );
		await dialog
			.getByLabel( 'What do you want?' )
			.fill( 'Send new posts with their title' );
		await dialog.getByRole( 'button', { name: 'Propose' } ).click();

		await expect( dialog ).toContainText(
			'Enter the destination URL, and its authentication if the receiver needs it.'
		);
		await expect( dialog ).toContainText(
			'A destination from the proposal was left out.'
		);
		await expect( dialog ).toContainText( 'Published posts only.' );
		await expect(
			dialog.getByRole( 'region', { name: 'Sample payload' } )
		).toContainText( '"title"' );
		await expect( dialog ).not.toContainText( 'crm.example.com' );
		await expectAccessible( page );

		await dialog.getByLabel( 'Flow name' ).fill( 'Posts from AI' );
		await dialog
			.getByRole( 'button', { name: 'Create draft flow' } )
			.click();
		await expect( dialog ).toBeHidden();
		await expect( page ).toHaveURL( /view=flow&flow=[1-9]/ );
		await expect( page.getByLabel( 'Flow name' ) ).toHaveValue(
			'Posts from AI'
		);

		const id = Number(
			new URL( page.url() ).searchParams.get( 'flow' ) ?? '0'
		);
		const created = await flow( requestUtils, id );
		expect( created.enabled ).toBe( false );
		expect( created.active_revision ).toBeNull();
		expect( created.has_draft ).toBe( true );
		const definition = JSON.parse( created.definition ?? '{}' );
		expect( definition.destination.url ).toBe( '' );
		expect(
			definition.payload.entries.map(
				( entry: { key: string } ) => entry.key
			)
		).toEqual( [ 'title', 'id' ] );
		expect( await deliveryCount( requestUtils ) ).toBe( deliveries );
	} );

	test( 'formats a field with AI and saves the draft, refusing a draft that changed', async ( {
		page,
		requestUtils,
	} ) => {
		await open( page );
		test.skip(
			( await aiState( page ) ) === 'unsupported_wordpress',
			'The WordPress AI Client arrives in WordPress 7.0.'
		);
		await switchAssistant( requestUtils, true );
		const draft = await draftFlow( requestUtils, 'Field formatting' );

		await open( page, `view=flow&flow=${ draft.id }` );
		await page.getByRole( 'tab', { name: /^Payload/ } ).click();
		await page.getByRole( 'button', { name: 'Edit title' } ).click();
		await page
			.getByRole( 'button', { name: 'Ask AI to format this field' } )
			.click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Format title with AI',
		} );
		await dialog
			.getByLabel( 'What do you want?' )
			.fill( 'Remove spaces at both ends and write it in capitals' );
		await dialog.getByRole( 'button', { name: 'Propose' } ).click();
		await expect( dialog ).toContainText( 'Proposed formatting steps' );
		await expect( dialog ).toContainText( 'Trim whitespace' );
		await expect( dialog ).toContainText( 'Uppercase' );
		await expectAccessible( page );
		await dialog
			.getByRole( 'button', {
				name: 'Use these steps and save the draft',
			} )
			.click();
		await expect( dialog ).toBeHidden();
		await expect(
			app( page ).getByText(
				'Draft saved with the formatting from the AI assistant.'
			)
		).toBeVisible();

		// Applying saves the draft at once (D102); nothing is published or switched on.
		const saved = await flow( requestUtils, draft.id );
		const title = JSON.parse( saved.definition ?? '{}' ).payload
			.entries[ 2 ];
		expect(
			title.value.transforms.map( ( step: { id: string } ) => step.id )
		).toEqual( [ 'text.trim', 'text.upper' ] );
		expect( saved.enabled ).toBe( false );
		expect( saved.active_revision ).toBeNull();
		// Nothing is left unsaved: Ask AI, offered only on a saved draft, stays available.
		await expect(
			page.getByRole( 'button', { name: 'Ask AI to format this field' } )
		).toBeEnabled();

		// Someone else saves after the proposal arrives: Apply is refused and their change kept.
		await page
			.getByRole( 'button', { name: 'Ask AI to format this field' } )
			.click();
		await dialog.getByLabel( 'What do you want?' ).fill( 'Capitals' );
		await dialog.getByRole( 'button', { name: 'Propose' } ).click();
		await expect( dialog ).toContainText( 'Uppercase' );
		await requestUtils.rest( {
			method: 'PATCH',
			path: `/webhook-craft/v1/flows/${ draft.id }`,
			data: {
				lock_version: saved.lock_version,
				name: 'Renamed elsewhere',
			},
		} );
		await dialog
			.getByRole( 'button', {
				name: 'Use these steps and save the draft',
			} )
			.click();
		await expect( dialog ).toContainText(
			'The draft changed since this proposal. Close this, reload the flow and ask again.'
		);
		const kept = await flow( requestUtils, draft.id );
		expect( kept.name ).toBe( 'Renamed elsewhere' );
		expect( kept.lock_version ).toBe( saved.lock_version + 1 );
		await dialog.getByRole( 'button', { name: 'Close' } ).click();

		// Asking again on the old version is refused before the provider is asked.
		await page
			.getByRole( 'button', { name: 'Ask AI to format this field' } )
			.click();
		await dialog.getByLabel( 'What do you want?' ).fill( 'Capitals' );
		await dialog.getByRole( 'button', { name: 'Propose' } ).click();
		await expect( dialog ).toContainText(
			'This flow was changed somewhere else since you opened it.'
		);
	} );

	test( 'shows a failed answer in the panel and leaves manual editing working', async ( {
		page,
		requestUtils,
	} ) => {
		await open( page );
		test.skip(
			( await aiState( page ) ) === 'unsupported_wordpress',
			'The WordPress AI Client arrives in WordPress 7.0.'
		);
		await switchAssistant( requestUtils, true );
		await open( page );

		await page.getByRole( 'button', { name: 'Create with AI' } ).click();
		const dialog = page.getByRole( 'dialog', {
			name: 'Create a flow with AI',
		} );
		await dialog
			.getByLabel( 'What do you want?' )
			.fill( '[fail] Send new posts' );
		await dialog.getByRole( 'button', { name: 'Propose' } ).click();
		await expect( dialog ).toContainText(
			'The AI provider’s answer could not be used.'
		);
		await expect( dialog.getByLabel( 'What do you want?' ) ).toHaveValue(
			'[fail] Send new posts'
		);
		await expectAccessible( page );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();

		await page
			.getByRole( 'button', { name: 'Add flow', exact: true } )
			.click();
		await expect(
			page.getByRole( 'heading', {
				name: 'What should start this flow?',
			} )
		).toBeVisible();
	} );
} );
