/**
 * Internal dependencies
 */
import { OptionsForm } from '../src/components/OptionsForm';
import { JsonObject } from '../src/json/strict';
import { render } from './support';

describe( 'options form', () => {
	it( 'labels a list option with its title and shows its description', async () => {
		const { container, unmount } = await render(
			<OptionsForm
				optionsSchema={ {
					type: 'object',
					properties: {
						from: {
							type: 'array',
							title: 'From statuses',
							description: 'Old statuses that fire.',
							items: { type: 'string' },
						},
						to: {
							type: 'array',
							items: { type: 'string' },
						},
					},
				} }
				value={ new JsonObject( [ [ 'from', [ 'pending' ] ] ] ) }
				onChange={ () => undefined }
			/>
		);
		const labels = Array.from( container.querySelectorAll( 'label' ) ).map(
			( label ) => label.textContent
		);
		expect( labels ).toEqual( [ 'From statuses', 'to' ] );
		expect( container.textContent ).toContain( 'Old statuses that fire.' );
		expect( container.textContent ).toContain( 'pending' );
		// A list option without a description shows no help text.
		expect(
			container.querySelectorAll( '.components-base-control__help' )
		).toHaveLength( 1 );
		unmount();
	} );
} );
