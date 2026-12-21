import { ApiError } from '../src/api/client';
import { FocusableButton } from '../src/components/FocusableButton';
import { DIAGNOSTICS_FILE, DiagnosticsCard } from '../src/screens/Status';
import { button, click, fakeClient, render } from './support';

describe( 'diagnostics', () => {
	const createObjectURL = jest.fn( () => 'blob:diagnostics' );
	const revokeObjectURL = jest.fn();
	let saved: HTMLAnchorElement[] = [];

	beforeEach( () => {
		saved = [];
		Object.assign( URL, { createObjectURL, revokeObjectURL } );
		jest.spyOn( HTMLAnchorElement.prototype, 'click' ).mockImplementation(
			function ( this: HTMLAnchorElement ) {
				saved.push( this );
			}
		);
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		createObjectURL.mockClear();
		revokeObjectURL.mockClear();
	} );

	it( 'saves the server’s diagnostics as a JSON file, asking for nothing else', async () => {
		const diagnostics = {
			format: 'webhook-craft-diagnostics-v1',
			versions: { plugin: '0.1.0' },
			health: { schema: 'current' },
		};
		const client = fakeClient( { 'GET diagnostics': diagnostics } );
		const { container, unmount } = await render(
			<DiagnosticsCard client={ client } />
		);

		await click( button( container, 'Download diagnostics' ) );

		expect(
			client.sent.map( ( s ) => `${ s.method } ${ s.path }` )
		).toEqual( [ 'GET diagnostics' ] );
		expect( saved ).toHaveLength( 1 );
		expect( saved[ 0 ]?.download ).toBe( DIAGNOSTICS_FILE );
		expect( saved[ 0 ]?.href ).toBe( 'blob:diagnostics' );
		const blob = (
			createObjectURL.mock.calls[ 0 ] as unknown as [ Blob ]
		 )[ 0 ];
		expect( blob.type ).toBe( 'application/json' );
		expect( revokeObjectURL ).toHaveBeenCalledWith( 'blob:diagnostics' );
		unmount();
	} );

	it( 'shows the reason when the file cannot be made, and saves nothing', async () => {
		const client = fakeClient( {
			'GET diagnostics': new ApiError(
				'webhook_craft_database_error',
				500
			),
		} );
		const { container, unmount } = await render(
			<DiagnosticsCard client={ client } />
		);

		await click( button( container, 'Download diagnostics' ) );

		expect( saved ).toHaveLength( 0 );
		expect(
			container.querySelector( '.components-notice' )
		).not.toBeNull();
		unmount();
	} );
} );

describe( 'focusable disabled buttons', () => {
	it( 'stay focusable, are announced as unavailable, ignore clicks and pass no unknown prop', async () => {
		const errors = jest.spyOn( console, 'error' );
		const onClick = jest.fn();
		const { container, unmount } = await render(
			<FocusableButton variant="primary" disabled onClick={ onClick }>
				Queue replay
			</FocusableButton>
		);
		const element = button( container, 'Queue replay' );

		expect( element?.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( element?.disabled ).toBe( false );
		expect( element?.hasAttribute( 'accessiblewhendisabled' ) ).toBe(
			false
		);
		await click( element );
		expect( onClick ).not.toHaveBeenCalled();
		expect( errors ).not.toHaveBeenCalled();
		unmount();

		const enabled = await render(
			<FocusableButton variant="primary" onClick={ onClick }>
				Queue replay
			</FocusableButton>
		);
		const live = button( enabled.container, 'Queue replay' );
		expect( live?.hasAttribute( 'aria-disabled' ) ).toBe( false );
		await click( live );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
		enabled.unmount();
		errors.mockRestore();
	} );
} );
