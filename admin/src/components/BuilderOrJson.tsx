/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useDrafts } from '../editor/drafts';
import type { JsonValue } from '../json/strict';
import { JsonTextField } from './JsonTextField';

interface Props {
	/** The definition member and draft key of the JSON text, such as `payload`. */
	member: 'payload' | 'conditions';
	jsonLabel: string;
	jsonHelp: string;
	rows?: number;
	value: JsonValue;
	onChange: ( value: JsonValue ) => void;
	/** The visual builder; its drafts are keyed under `<member>/tree`. */
	children: ReactNode;
}

/**
 * A visual builder with the same member as exact JSON text, one at a time. Switching is
 * refused while the side being left holds text that is not accepted, so nothing typed is
 * dropped silently; while the JSON text is not accepted, the JSON stays shown.
 *
 * @param props           Props.
 * @param props.member
 * @param props.jsonLabel
 * @param props.jsonHelp
 * @param props.rows
 * @param props.value
 * @param props.onChange
 * @param props.children
 */
export function BuilderOrJson( {
	member,
	jsonLabel,
	jsonHelp,
	rows = 16,
	value,
	onChange,
	children,
}: Props ) {
	const drafts = useDrafts();
	const jsonInvalid = ( drafts?.get( member )?.error ?? null ) !== null;
	const builderInvalid = drafts?.invalidUnder( `${ member }/tree` ) ?? false;
	const [ json, setJson ] = useState( jsonInvalid );
	const showJson = json || jsonInvalid;

	return (
		<div className="webhook-craft-builder">
			<div className="webhook-craft-builder-switch">
				{ showJson ? (
					<Button
						variant="secondary"
						disabled={ jsonInvalid }
						accessibleWhenDisabled
						onClick={ () => setJson( false ) }
					>
						{ __( 'Use the visual builder', 'webhook-craft' ) }
					</Button>
				) : (
					<Button
						variant="secondary"
						disabled={ builderInvalid }
						accessibleWhenDisabled
						onClick={ () => setJson( true ) }
					>
						{ __( 'Edit as JSON', 'webhook-craft' ) }
					</Button>
				) }
				{ showJson && jsonInvalid && (
					<span className="webhook-craft-hint">
						{ __(
							'Fix the JSON before going back to the builder.',
							'webhook-craft'
						) }
					</span>
				) }
				{ ! showJson && builderInvalid && (
					<span className="webhook-craft-hint">
						{ __(
							'Fix the highlighted fields before editing as JSON.',
							'webhook-craft'
						) }
					</span>
				) }
			</div>
			{ showJson ? (
				<JsonTextField
					draftKey={ member }
					label={ jsonLabel }
					help={ jsonHelp }
					value={ value }
					rows={ rows }
					onChange={ ( next ) => {
						drafts?.clear( `${ member }/tree` );
						onChange( next );
					} }
				/>
			) : (
				children
			) }
		</div>
	);
}
