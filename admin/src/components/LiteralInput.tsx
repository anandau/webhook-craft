/**
 * WordPress dependencies
 */
import { SelectControl, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useDrafts } from '../editor/drafts';
import { JsonObject } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { JsonTextField } from './JsonTextField';
import { WholeNumberField } from './WholeNumberField';

type LiteralMode = 'text' | 'number' | 'boolean' | 'null' | 'json';

function literalMode( value: JsonValue ): LiteralMode {
	if ( typeof value === 'string' ) {
		return 'text';
	}
	if ( typeof value === 'number' ) {
		return 'number';
	}
	if ( typeof value === 'boolean' ) {
		return 'boolean';
	}
	return value === null ? 'null' : 'json';
}

/**
 * The value a fixed value starts with when its type is chosen. Null stays null.
 *
 * @param mode Chosen type.
 */
function starterLiteral( mode: string ): JsonValue {
	switch ( mode ) {
		case 'number':
			return 0;
		case 'boolean':
			return false;
		case 'null':
			return null;
		case 'json':
			return new JsonObject();
		default:
			return '';
	}
}

export interface LiteralInputProps {
	label: string;
	path: string;
	value: JsonValue;
	onChange: ( value: JsonValue ) => void;
}

/**
 * A typed fixed value: text, whole number, true or false, null, or JSON for an object or a
 * list. A decimal, such as an amount, is written as text so it keeps its exact digits.
 *
 * @param props          Props.
 * @param props.label
 * @param props.path
 * @param props.value
 * @param props.onChange
 */
export function LiteralInput( {
	label,
	path,
	value,
	onChange,
}: LiteralInputProps ) {
	const drafts = useDrafts();
	const mode = literalMode( value );

	return (
		<div className="webhook-craft-literal">
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: value label. */
					__( '%s: type', 'webhook-craft' ),
					label
				) }
				value={ mode }
				options={ [
					{ value: 'text', label: __( 'Text', 'webhook-craft' ) },
					{
						value: 'number',
						label: __( 'Whole number', 'webhook-craft' ),
					},
					{
						value: 'boolean',
						label: __( 'True or false', 'webhook-craft' ),
					},
					{
						value: 'null',
						label: __( 'Null (no value)', 'webhook-craft' ),
					},
					{
						value: 'json',
						label: __( 'Object or list (JSON)', 'webhook-craft' ),
					},
				] }
				onChange={ ( next: string ) => {
					drafts?.clear( path );
					onChange( starterLiteral( next ) );
				} }
			/>
			{ mode === 'text' && (
				<TextareaControl
					__nextHasNoMarginBottom
					rows={ 2 }
					label={ label }
					help={ __(
						'Line breaks are kept. Write amounts as text, such as 12.50, to keep their exact digits.',
						'webhook-craft'
					) }
					value={ typeof value === 'string' ? value : '' }
					onChange={ ( next: string ) => onChange( next ) }
				/>
			) }
			{ mode === 'number' && (
				<WholeNumberField
					draftKey={ path }
					label={ label }
					value={ typeof value === 'number' ? value : 0 }
					onChange={ ( next ) => onChange( next ?? 0 ) }
				/>
			) }
			{ mode === 'boolean' && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ label }
					value={ value === true ? 'true' : 'false' }
					options={ [
						{ value: 'true', label: __( 'True', 'webhook-craft' ) },
						{
							value: 'false',
							label: __( 'False', 'webhook-craft' ),
						},
					] }
					onChange={ ( next: string ) => onChange( next === 'true' ) }
				/>
			) }
			{ mode === 'json' && (
				<JsonTextField
					draftKey={ path }
					label={ label }
					value={ value }
					rows={ 4 }
					onChange={ onChange }
				/>
			) }
		</div>
	);
}
