import { parseFlowDetail } from '../src/api/flows';
import { PreviewPanel } from '../src/screens/PreviewPanel';
import {
	button,
	click,
	fakeClient,
	flowSummary,
	flush,
	render,
} from './support';

const flow = parseFlowDetail( {
	...flowSummary(),
	definition: '{}',
	definition_source: 'draft',
	issues: [],
} );

const answer = {
	valid: true,
	matched: true,
	payload_json: '{"total":12.50,"items":[]}',
	request: {
		method: 'POST',
		url_masked: 'https://hooks.example.com/…',
		header_names: [ 'Content-Type' ],
		content_type: 'application/json',
		body: null,
		authentication: 'none',
		timeout: 15,
	},
	redacted: false,
	trace: [],
	warnings: [],
	errors: [],
};

describe( 'preview panel', () => {
	it( 'previews the saved flow at its lock version and shows the payload exactly', async () => {
		const client = fakeClient( {
			'GET samples': {
				items: [
					{
						kind: 'synthetic',
						id: 'synthetic.post.basic',
						label: 'Sample post (synthetic)',
					},
				],
			},
			'POST preview': answer,
		} );
		const { container, unmount } = await render(
			<PreviewPanel
				client={ client }
				flow={ flow }
				triggerId="wp.post.published"
				unsaved={ null }
				onClose={ () => {} }
			/>
		);
		await flush();
		await click( button( container, 'Run preview' ) );

		expect( client.sent[ client.sent.length - 1 ]?.body ).toEqual( {
			flow_id: 7,
			lock_version: 3,
			sample: { synthetic: 'synthetic.post.basic' },
		} );
		expect( container.querySelector( 'pre' )?.textContent ).toBe(
			'{\n  "total": 12.50,\n  "items": []\n}'
		);
		expect( container.textContent ).toContain(
			'https://hooks.example.com/…'
		);
		unmount();
	} );

	it( 'previews unsaved text without saving it', async () => {
		const client = fakeClient( {
			'GET samples': {
				items: [
					{ kind: 'record', type: 'post', id: 12, label: 'Hello' },
				],
			},
			'POST preview': { ...answer, payload_json: null, redacted: true },
		} );
		const { container, unmount } = await render(
			<PreviewPanel
				client={ client }
				flow={ flow }
				triggerId="wp.post.published"
				unsaved='{"draft":1}'
				onClose={ () => {} }
			/>
		);
		await flush();
		await click( button( container, 'Run preview' ) );

		expect( client.sent[ client.sent.length - 1 ]?.body ).toEqual( {
			definition: '{"draft":1}',
			sample: { type: 'post', id: 12 },
		} );
		expect( container.textContent ).toContain( 'personal data' );
		expect( client.sent.some( ( sent ) => sent.method === 'PATCH' ) ).toBe(
			false
		);
		unmount();
	} );
} );
