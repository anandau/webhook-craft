import { ApiError, createClient, endpoint } from '../src/api/client';

// jsdom has no Fetch API classes; the client only reads these members.
function response( status: number, body: unknown ): Promise< Response > {
	return Promise.resolve( {
		ok: status >= 200 && status < 300,
		status,
		headers: {} as Headers,
		json: () => Promise.resolve( body ),
	} as Response );
}

describe( 'REST client', () => {
	it( 'builds route URLs for pretty and plain permalinks', () => {
		expect(
			endpoint(
				'https://shop.test/wp-json/webhook-craft/v1/',
				'flows/3',
				{ page: 2, search: undefined }
			)
		).toBe( 'https://shop.test/wp-json/webhook-craft/v1/flows/3?page=2' );
		expect(
			endpoint(
				'https://shop.test/?rest_route=/webhook-craft/v1/',
				'flows',
				{ enabled: true }
			)
		).toBe(
			'https://shop.test/?rest_route=%2Fwebhook-craft%2Fv1%2Fflows&enabled=true'
		);
	} );

	it( 'sends the nonce and JSON, with the login cookie', async () => {
		const fetcher = jest.fn( () => response( 200, { ok: true } ) );
		const client = createClient(
			'https://shop.test/wp-json/webhook-craft/v1/',
			'abc123',
			fetcher
		);
		await client.send( 'PATCH', 'flows/1', { lock_version: 2 } );

		expect( fetcher ).toHaveBeenCalledWith(
			'https://shop.test/wp-json/webhook-craft/v1/flows/1',
			{
				method: 'PATCH',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'X-WP-Nonce': 'abc123',
					'Content-Type': 'application/json',
				},
				body: '{"lock_version":2}',
			}
		);
	} );

	it( 'turns error answers into stable codes with their details', async () => {
		const fetcher = jest.fn( () =>
			response( 422, {
				code: 'webhook_craft_definition_invalid',
				message: 'Invalid.',
				data: {
					status: 422,
					errors: [
						{
							code: 'webhook_craft_url_not_https',
							pointer: '/destination/url',
						},
						'junk',
					],
				},
			} )
		);
		const client = createClient(
			'https://shop.test/wp-json/webhook-craft/v1/',
			'n',
			fetcher
		);

		await expect(
			client.send( 'POST', 'flows/1/publish', {} )
		).rejects.toEqual(
			new ApiError( 'webhook_craft_definition_invalid', 422, [
				{
					code: 'webhook_craft_url_not_https',
					pointer: '/destination/url',
				},
			] )
		);
	} );

	it( 'reports a network failure and a missing configuration', async () => {
		const failing = createClient(
			'https://shop.test/wp-json/webhook-craft/v1/',
			'n',
			() => Promise.reject( new Error( 'offline' ) )
		);
		await expect( failing.get( 'flows' ) ).rejects.toMatchObject( {
			code: 'webhook_craft_network_error',
		} );

		const unconfigured = createClient( '', 'n', jest.fn() );
		await expect( unconfigured.get( 'flows' ) ).rejects.toMatchObject( {
			code: 'webhook_craft_client_not_configured',
		} );
	} );
} );
