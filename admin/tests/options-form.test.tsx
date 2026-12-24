/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { OptionsForm } from '../src/components/OptionsForm';
import { JsonObject } from '../src/json/strict';
import { choose, render, select } from './support';

// An any-value option, like the Default value transformer's `value`.
const anyValue = {
	type: 'object',
	properties: { value: {} },
	required: [ 'value' ],
};

const changes: JsonObject[] = [];

/**
 * Keeps the form's value in state, as the editor does, and records each change.
 *
 * @param props         Props.
 * @param props.initial Starting value.
 */
function Stateful( { initial }: { initial: JsonObject } ) {
	const [ value, setValue ] = useState( initial );
	return (
		<OptionsForm
			optionsSchema={ anyValue }
			value={ value }
			onChange={ ( next ) => {
				changes.push( next );
				setValue( next );
			} }
		/>
	);
}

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

	it( 'keeps a null any-value option through a rerender and a reload', async () => {
		changes.length = 0;
		const { container, unmount } = await render(
			<Stateful initial={ new JsonObject( [ [ 'value', 'x' ] ] ) } />
		);
		await choose( select( container, 'value: type' ), 'null' );
		const saved = changes[ changes.length - 1 ];
		expect( saved?.get( 'value' ) ).toBeNull();
		expect( saved?.has( 'value' ) ).toBe( true );
		// After the rerender the control still says null, not empty text.
		expect( select( container, 'value: type' )?.value ).toBe( 'null' );
		unmount();

		// Reloaded from the saved options, null is still null; a missing option starts as text.
		const reloaded = await render(
			<Stateful initial={ new JsonObject( [ [ 'value', null ] ] ) } />
		);
		expect( select( reloaded.container, 'value: type' )?.value ).toBe(
			'null'
		);
		reloaded.unmount();
		const missing = await render(
			<Stateful initial={ new JsonObject() } />
		);
		expect( select( missing.container, 'value: type' )?.value ).toBe(
			'text'
		);
		missing.unmount();
	} );
} );
