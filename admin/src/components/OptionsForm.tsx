/**
 * WordPress dependencies
 */
import {
	CheckboxControl,
	FormTokenField,
	SelectControl,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { OptionsSchema } from '../api/flows';
import { JsonObject } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { JsonTextField } from './JsonTextField';
import { LiteralInput } from './LiteralInput';
import { WholeNumberField } from './WholeNumberField';

type Schema = Record< string, unknown >;

function schema( value: unknown ): Schema {
	return typeof value === 'object' &&
		value !== null &&
		! Array.isArray( value )
		? ( value as Schema )
		: {};
}

/**
 * Whether a property is one this form renders as a control: text, integer, true/false, a
 * choice from a list, or a list of texts.
 *
 * @param property Property schema.
 */
function supported( property: Schema ): boolean {
	if ( Array.isArray( property.enum ) ) {
		return property.enum.every( ( entry ) => typeof entry === 'string' );
	}

	switch ( property.type ) {
		case 'string':
		case 'integer':
		case 'boolean':
			return true;
		case 'array':
			return schema( property.items ).type === 'string';
		case undefined:
			// Any JSON value, such as a default value: a typed value input.
			return true;
		default:
			return false;
	}
}

/**
 * The visible form of text that is only spaces, tabs or line breaks, which a text box shows
 * as empty.
 *
 * @param text Text.
 */
export function whitespaceHint( text: string ): string | null {
	if ( text === '' || text.trim() !== '' ) {
		return null;
	}
	const names = Array.from( text ).map( ( character ) => {
		switch ( character ) {
			case '\n':
				return __( 'line break', 'webhook-craft' );
			case '\t':
				return __( 'tab', 'webhook-craft' );
			case '\r':
				return __( 'carriage return', 'webhook-craft' );
			default:
				return __( 'space', 'webhook-craft' );
		}
	} );

	return sprintf(
		/* translators: %s: list of invisible characters, such as "line break". */
		__( 'Current value: %s.', 'webhook-craft' ),
		names.join( ', ' )
	);
}

interface Props {
	optionsSchema: OptionsSchema;
	value: JsonObject;
	onChange: ( value: JsonObject ) => void;
	/** Draft key of the options; the trigger's by default. */
	draftKey?: string;
	/** Label of the JSON text used when the form cannot render the schema. */
	jsonLabel?: string;
}

/**
 * Options as form controls, from an options schema (a trigger's or a transformer's). An
 * optional option left empty is removed, so its default applies; a required text option
 * keeps empty text, which can be a valid value (such as replacing with nothing). When the schema has a shape this form does
 * not render, the options are edited as JSON text instead. The server validates either way.
 *
 * @param props               Props.
 * @param props.optionsSchema
 * @param props.value
 * @param props.onChange
 * @param props.draftKey
 * @param props.jsonLabel
 */
export function OptionsForm( {
	optionsSchema,
	value,
	onChange,
	draftKey = 'trigger/options',
	jsonLabel,
}: Props ) {
	const properties = Object.entries( schema( optionsSchema.properties ) ).map(
		( [ name, property ] ) => [ name, schema( property ) ] as const
	);

	if ( properties.length === 0 ) {
		return <p>{ __( 'This trigger has no options.', 'webhook-craft' ) }</p>;
	}

	if ( ! properties.every( ( [ , property ] ) => supported( property ) ) ) {
		return (
			<JsonTextField
				draftKey={ draftKey }
				label={
					jsonLabel ?? __( 'Trigger options (JSON)', 'webhook-craft' )
				}
				value={ value }
				rows={ 8 }
				accept={ ( next ) =>
					next instanceof JsonObject
						? null
						: __(
								'The options must be an object, such as {}.',
								'webhook-craft'
							)
				}
				onChange={ ( next ) => {
					if ( next instanceof JsonObject ) {
						onChange( next );
					}
				} }
			/>
		);
	}

	const required = Array.isArray( optionsSchema.required )
		? optionsSchema.required.filter(
				( entry ): entry is string => typeof entry === 'string'
			)
		: [];
	const set = ( name: string, next: JsonValue | undefined ) =>
		onChange(
			next === undefined
				? value.without( name )
				: value.with( name, next )
		);

	return (
		<div className="webhook-craft-options">
			{ properties.map( ( [ name, property ] ) => {
				const label =
					typeof property.title === 'string' ? property.title : name;
				const help =
					typeof property.description === 'string'
						? property.description
						: undefined;
				const current = value.get( name );

				if ( Array.isArray( property.enum ) ) {
					return (
						<SelectControl
							key={ name }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ label }
							help={ help }
							value={ typeof current === 'string' ? current : '' }
							options={ [
								{
									value: '',
									label: __( 'Default', 'webhook-craft' ),
								},
								...( property.enum as string[] ).map(
									( entry ) => ( {
										value: entry,
										label: entry,
									} )
								),
							] }
							onChange={ ( next: string ) =>
								set( name, next === '' ? undefined : next )
							}
						/>
					);
				}

				if ( property.type === undefined ) {
					return (
						<div key={ name }>
							<LiteralInput
								label={ label }
								path={ `${ draftKey }/${ name }` }
								// Only a missing option starts as empty text; a stored null stays null.
								value={ current === undefined ? '' : current }
								onChange={ ( next ) => set( name, next ) }
							/>
							{ help !== undefined && (
								<p className="components-base-control__help">
									{ help }
								</p>
							) }
						</div>
					);
				}

				switch ( property.type ) {
					case 'boolean':
						return (
							<CheckboxControl
								key={ name }
								__nextHasNoMarginBottom
								label={ label }
								help={ help }
								checked={ current === true }
								onChange={ ( next: boolean ) =>
									set( name, next )
								}
							/>
						);
					case 'integer':
						return (
							<WholeNumberField
								key={ name }
								draftKey={ `${ draftKey }/${ name }` }
								label={ label }
								help={ help }
								optional
								value={
									typeof current === 'number' ? current : null
								}
								onChange={ ( next ) =>
									set( name, next ?? undefined )
								}
							/>
						);
					case 'array':
						// The token field takes no help text, so the description follows it.
						return (
							<div key={ name }>
								<FormTokenField
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									label={ label }
									value={
										Array.isArray( current )
											? current.filter(
													( item ): item is string =>
														typeof item === 'string'
												)
											: []
									}
									onChange={ ( tokens ) => {
										const items = tokens.map( ( token ) =>
											typeof token === 'string'
												? token
												: token.value
										);
										set(
											name,
											items.length === 0
												? undefined
												: items
										);
									} }
								/>
								{ help !== undefined && (
									<p className="components-base-control__help">
										{ help }
									</p>
								) }
							</div>
						);
					default:
						// Multiline, so a text option such as a separator can hold a
						// line break.
						return (
							<TextareaControl
								key={ name }
								rows={ 1 }
								__nextHasNoMarginBottom
								label={ label }
								help={
									[
										help,
										typeof current === 'string'
											? whitespaceHint( current )
											: null,
									]
										.filter( Boolean )
										.join( ' ' ) || undefined
								}
								value={
									typeof current === 'string' ? current : ''
								}
								onChange={ ( next: string ) =>
									// Empty text removes an optional option, so its default
									// applies; a required option keeps the empty text.
									set(
										name,
										next === '' &&
											! required.includes( name )
											? undefined
											: next
									)
								}
							/>
						);
				}
			} ) }
		</div>
	);
}
