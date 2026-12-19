import { parseBoot, parseSystemStatus } from '../src/boot';

describe( 'parseSystemStatus', () => {
	it( 'falls back safely for malformed boot data', () => {
		for ( const raw of [ undefined, null, 'x', 42, [] ] ) {
			const status = parseSystemStatus( raw );
			expect( status.pluginVersion ).toBe( 'unknown' );
			expect( status.masterKey ).toBe( 'unknown' );
			expect( status.databaseSchema ).toBe( 'unknown' );
			expect( status.woocommerceVersion ).toBeNull();
			expect( status.abilitiesApi ).toBe( false );
		}
	} );

	it( 'only treats strict true as available', () => {
		const status = parseSystemStatus( {
			abilitiesApi: 'true',
			aiClient: 1,
			sodium: true,
			multisite: false,
		} );
		expect( status.abilitiesApi ).toBe( false );
		expect( status.aiClient ).toBe( false );
		expect( status.sodium ).toBe( true );
	} );

	it( 'accepts known master key states and rejects others', () => {
		expect( parseSystemStatus( { masterKey: 'ready' } ).masterKey ).toBe(
			'ready'
		);
		expect(
			parseSystemStatus( { masterKey: 'malformed' } ).masterKey
		).toBe( 'malformed' );
		expect(
			parseSystemStatus( { masterKey: 'leaked-value' } ).masterKey
		).toBe( 'unknown' );
	} );

	it( 'accepts known database schema states and rejects others', () => {
		for ( const state of [ 'current', 'pending', 'newer' ] ) {
			expect(
				parseSystemStatus( { databaseSchema: state } ).databaseSchema
			).toBe( state );
		}
		expect(
			parseSystemStatus( { databaseSchema: 'migrated' } ).databaseSchema
		).toBe( 'unknown' );
	} );

	it( 'accepts known outbound delivery states and rejects others', () => {
		for ( const state of [
			'allowed',
			'webhook_craft_outbound_disabled',
			'webhook_craft_origin_mismatch',
			'webhook_craft_curl_unavailable',
		] ) {
			expect(
				parseSystemStatus( { outboundDelivery: state } )
					.outboundDelivery
			).toBe( state );
		}
		expect(
			parseSystemStatus( { outboundDelivery: 'https://hooks.example' } )
				.outboundDelivery
		).toBe( 'unknown' );
		expect( parseSystemStatus( undefined ).outboundDelivery ).toBe(
			'unknown'
		);
	} );

	it( 'reports WooCommerce as optional when absent', () => {
		expect(
			parseSystemStatus( { woocommerceVersion: '' } ).woocommerceVersion
		).toBeNull();
		expect(
			parseSystemStatus( { woocommerceVersion: '9.0.0' } )
				.woocommerceVersion
		).toBe( '9.0.0' );
	} );
} );

describe( 'parseBoot', () => {
	const origin = 'https://shop.test';

	it( 'keeps same-origin URLs, a well-formed nonce and strict capabilities', () => {
		const boot = parseBoot(
			{
				restRoot: 'https://shop.test/wp-json/webhook-craft/v1/',
				adminUrl: '/wp-admin/admin.php?page=webhook-craft',
				nonce: '0a1b2c3d4e',
				capabilities: { manageFlows: true, manageSettings: 'yes' },
			},
			origin
		);
		expect( boot.restRoot ).toBe(
			'https://shop.test/wp-json/webhook-craft/v1/'
		);
		expect( boot.adminUrl ).toBe(
			'https://shop.test/wp-admin/admin.php?page=webhook-craft'
		);
		expect( boot.nonce ).toBe( '0a1b2c3d4e' );
		expect( boot.capabilities.manageFlows ).toBe( true );
		expect( boot.capabilities.manageSettings ).toBe( false );
	} );

	it( 'drops another origin and a malformed nonce, so the nonce is never sent elsewhere', () => {
		const boot = parseBoot(
			{ restRoot: 'https://evil.test/wp-json/', nonce: '<script>' },
			origin
		);
		expect( boot.restRoot ).toBe( '' );
		expect( boot.nonce ).toBe( '' );
		expect( parseBoot( null, origin ).capabilities.manageFlows ).toBe(
			false
		);
	} );
} );
