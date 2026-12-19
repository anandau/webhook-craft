/**
 * The trigger, destination and delivery tabs. Each edits its own members of the definition
 * tree and keeps every other member as it was. The server validates what is saved.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { listCredentials } from '../api/flows';
import type { Catalog, CredentialOption } from '../api/flows';
import { JsonTextField } from '../components/JsonTextField';
import { OptionsForm } from '../components/OptionsForm';
import { JsonObject, setIn } from '../json/strict';
import { failureMessage } from '../messages';
import { array, headerValues, headers, integer, object, text } from './model';
import type { HeaderRow } from './model';

interface TabProps {
	root: JsonObject;
	catalog: Catalog;
	onChange: ( root: JsonObject ) => void;
}

/**
 * A whole number typed into a field, or null while it is not one.
 *
 * @param value Typed text.
 */
function whole( value: string ): number | null {
	if ( ! /^-?[0-9]+$/.test( value.trim() ) ) {
		return null;
	}

	const parsed = Number( value.trim() );
	return Number.isSafeInteger( parsed ) ? parsed : null;
}

export function TriggerTab( {
	root,
	catalog,
	onChange,
	onInvalid,
}: TabProps & { onInvalid: ( bad: boolean ) => void } ) {
	const id = text( root, '/trigger/id' );
	const trigger = catalog.triggers.find( ( entry ) => entry.id === id );

	return (
		<div>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'When this happens', 'webhook-craft' ) }
				value={ id }
				options={ [
					...( trigger === undefined && id !== ''
						? [ { value: id, label: id, disabled: true } ]
						: [] ),
					...catalog.triggers.map( ( entry ) => ( {
						value: entry.id,
						label: entry.label,
					} ) ),
				] }
				onChange={ ( next: string ) => {
					// Options belong to a trigger; another trigger starts with its defaults.
					onInvalid( false );
					onChange(
						setIn(
							setIn( root, [ 'trigger', 'id' ], next ),
							[ 'trigger', 'options' ],
							new JsonObject()
						)
					);
				} }
			/>
			{ trigger === undefined ? (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This trigger is not available on this site, for example because the plugin that provides it is inactive.',
						'webhook-craft'
					) }
				</Notice>
			) : (
				<>
					<p className="description">{ trigger.description }</p>
					<OptionsForm
						optionsSchema={ trigger.optionsSchema }
						value={ object( root, '/trigger/options' ) }
						onChange={ ( options ) => {
							onInvalid( options === null );
							if ( options !== null ) {
								onChange(
									setIn(
										root,
										[ 'trigger', 'options' ],
										options
									)
								);
							}
						} }
					/>
				</>
			) }
		</div>
	);
}

type Choice = { value: string; label: string };

const BODY_FORMATS: readonly string[] = [ 'json', 'form', 'text', 'none' ];

export function DestinationTab( {
	root,
	catalog,
	client,
	canListCredentials,
	onChange,
	onInvalid,
}: TabProps & {
	client: Client;
	canListCredentials: boolean;
	onInvalid: ( bad: boolean ) => void;
} ) {
	const [ timeout, setTimeoutText ] = useState( () =>
		String( integer( root, '/destination/timeout_seconds' ) ?? '' )
	);
	const set = (
		member: string,
		value: Parameters< JsonObject[ 'with' ] >[ 1 ]
	) => onChange( setIn( root, [ 'destination', member ], value ) );
	const rows = headers( root );
	const setRows = ( next: HeaderRow[] ) =>
		set( 'headers', headerValues( next ) );
	const authentication = object( root, '/destination/authentication' );
	const authType =
		typeof authentication.get( 'type' ) === 'string'
			? ( authentication.get( 'type' ) as string )
			: 'none';
	const limits = catalog.limits;

	return (
		<div className="webhook-craft-destination">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="url"
				label={ __( 'Send to (HTTPS address)', 'webhook-craft' ) }
				help={ __(
					'Only public HTTPS addresses on port 443 or 8080 are allowed. The address is stored encrypted and lists show only its host.',
					'webhook-craft'
				) }
				value={ text( root, '/destination/url' ) }
				autoComplete="off"
				onChange={ ( next: string ) => set( 'url', next ) }
			/>
			<div className="webhook-craft-row">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Method', 'webhook-craft' ) }
					value={ text( root, '/destination/method' ) }
					options={ catalog.methods.map( ( method ) => ( {
						value: method,
						label: method,
					} ) ) }
					onChange={ ( next: string ) => set( 'method', next ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Body format', 'webhook-craft' ) }
					value={ text( root, '/destination/body_format' ) }
					options={ BODY_FORMATS.map( ( format ): Choice => ( {
						value: format,
						label: format,
					} ) ) }
					onChange={ ( next: string ) => set( 'body_format', next ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'Timeout (seconds)', 'webhook-craft' ) }
					min={ limits.min_timeout }
					max={ limits.max_timeout }
					value={ timeout }
					onChange={ ( next: string ) => {
						setTimeoutText( next );
						const value = whole( next );
						onInvalid( value === null );
						if ( value !== null ) {
							set( 'timeout_seconds', value );
						}
					} }
				/>
			</div>

			<h3>{ __( 'Authentication', 'webhook-craft' ) }</h3>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Type', 'webhook-craft' ) }
				value={ authType }
				options={ catalog.authenticationTypes.map( ( type ) => ( {
					value: type,
					label: type,
				} ) ) }
				onChange={ ( next: string ) =>
					set(
						'authentication',
						next === 'none'
							? new JsonObject( [ [ 'type', 'none' ] ] )
							: new JsonObject( [
									[ 'type', next ],
									[
										'credential',
										typeof authentication.get(
											'credential'
										) === 'string'
											? ( authentication.get(
													'credential'
												) as string )
											: '',
									],
								] )
					)
				}
			/>
			{ authType !== 'none' && (
				<CredentialPicker
					client={ client }
					canList={ canListCredentials }
					type={ authType }
					value={
						typeof authentication.get( 'credential' ) === 'string'
							? ( authentication.get( 'credential' ) as string )
							: ''
					}
					onChange={ ( uuid ) =>
						set(
							'authentication',
							authentication.with( 'credential', uuid )
						)
					}
				/>
			) }

			<h3>{ __( 'Headers', 'webhook-craft' ) }</h3>
			<p className="description">
				{ __(
					'Fixed headers sent with every request. Put secrets in a credential, not here.',
					'webhook-craft'
				) }
			</p>
			{ rows.map( ( row, index ) => (
				<div className="webhook-craft-row" key={ index }>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Name', 'webhook-craft' ) }
						value={ row.name }
						onChange={ ( name: string ) =>
							setRows(
								rows.map( ( item, at ) =>
									at === index ? { ...item, name } : item
								)
							)
						}
					/>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Value', 'webhook-craft' ) }
						value={ row.value }
						onChange={ ( value: string ) =>
							setRows(
								rows.map( ( item, at ) =>
									at === index ? { ...item, value } : item
								)
							)
						}
					/>
					<Button
						variant="tertiary"
						isDestructive
						onClick={ () =>
							setRows(
								rows.filter( ( _item, at ) => at !== index )
							)
						}
					>
						{ __( 'Remove', 'webhook-craft' ) }
					</Button>
				</div>
			) ) }
			<Button
				variant="secondary"
				disabled={ rows.length >= ( limits.max_headers ?? 20 ) }
				onClick={ () =>
					setRows( [ ...rows, { name: '', value: '' } ] )
				}
			>
				{ __( 'Add header', 'webhook-craft' ) }
			</Button>

			<h3>{ __( 'Query parameters', 'webhook-craft' ) }</h3>
			<JsonTextField
				label={ __( 'Query (JSON)', 'webhook-craft' ) }
				help={ __(
					'A list of { "key": …, "value": node } entries, where each value is a literal or field node.',
					'webhook-craft'
				) }
				value={ array( root, '/destination/query' ) }
				rows={ 6 }
				onChange={ ( value ) => {
					onInvalid( ! Array.isArray( value ) );
					if ( Array.isArray( value ) ) {
						set( 'query', value );
					}
				} }
			/>
		</div>
	);
}

function CredentialPicker( {
	client,
	canList,
	type,
	value,
	onChange,
}: {
	client: Client;
	canList: boolean;
	type: string;
	value: string;
	onChange: ( uuid: string ) => void;
} ) {
	const [ options, setOptions ] = useState< CredentialOption[] | null >(
		null
	);
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		if ( ! canList ) {
			return undefined;
		}

		let current = true;
		listCredentials( client ).then(
			( items ) => current && setOptions( items ),
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, canList ] );

	if ( ! canList || options === null ) {
		return (
			<>
				{ error !== null && (
					<Notice status="warning" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Credential ID', 'webhook-craft' ) }
					help={ __(
						'The ID of an active credential of this type.',
						'webhook-craft'
					) }
					value={ value }
					onChange={ onChange }
				/>
			</>
		);
	}

	const matching = options.filter( ( option ) => option.type === type );

	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Credential', 'webhook-craft' ) }
			help={
				matching.length === 0
					? __(
							'No active credential of this type. Add one first.',
							'webhook-craft'
						)
					: __(
							'The secret is never shown; it is read when sending.',
							'webhook-craft'
						)
			}
			value={ value }
			options={ [
				{
					value: '',
					label: __( 'Choose a credential', 'webhook-craft' ),
				},
				...( value !== '' &&
				! matching.some( ( option ) => option.uuid === value )
					? [
							{
								value,
								label: __(
									'Unavailable credential',
									'webhook-craft'
								),
								disabled: true,
							},
						]
					: [] ),
				...matching.map( ( option ) => ( {
					value: option.uuid,
					label: option.name,
				} ) ),
			] }
			onChange={ onChange }
		/>
	);
}

export function DeliveryTab( { root, catalog, onChange }: TabProps ) {
	const set = (
		member: string,
		value: Parameters< JsonObject[ 'with' ] >[ 1 ]
	) => onChange( setIn( root, [ 'delivery', member ], value ) );
	const attempts = integer( root, '/delivery/max_attempts' );
	const idempotency = object( root, '/delivery/receiver_idempotency' );
	const header =
		typeof idempotency.get( 'header' ) === 'string'
			? ( idempotency.get( 'header' ) as string )
			: '';
	const max = catalog.limits.max_attempts ?? 10;

	return (
		<div className="webhook-craft-delivery">
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Attempts', 'webhook-craft' ) }
				help={ __(
					'How many times a delivery may be tried in all.',
					'webhook-craft'
				) }
				value={ attempts === null ? '' : String( attempts ) }
				options={ Array.from( { length: max }, ( _value, index ) => ( {
					value: String( index + 1 ),
					label: String( index + 1 ),
				} ) ) }
				onChange={ ( next: string ) =>
					set( 'max_attempts', Number( next ) )
				}
			/>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Retry', 'webhook-craft' ) }
				value={ text( root, '/delivery/retry_mode' ) }
				options={ [
					{
						value: 'safe_only' as string,
						label: __(
							'Only when the request surely did not arrive (no duplicates)',
							'webhook-craft'
						),
					},
					{
						value: 'at_least_once',
						label: __(
							'Also after a timeout (the receiver may get a duplicate)',
							'webhook-craft'
						),
					},
				] }
				onChange={ ( next: string ) => set( 'retry_mode', next ) }
			/>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'When a field has no value', 'webhook-craft' ) }
				value={ text( root, '/delivery/missing_value_policy' ) }
				options={ [
					{
						value: 'error' as string,
						label: __(
							'Do not send; record an error',
							'webhook-craft'
						),
					},
					{
						value: 'null',
						label: __( 'Send null', 'webhook-craft' ),
					},
				] }
				onChange={ ( next: string ) =>
					set( 'missing_value_policy', next )
				}
			/>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __(
					'Receiver idempotency header (optional)',
					'webhook-craft'
				) }
				help={ __(
					'If the receiver drops repeated requests that carry the same key in a header, name that header. Every attempt and preserving replays then send the same key.',
					'webhook-craft'
				) }
				value={ header }
				onChange={ ( next: string ) =>
					onChange(
						next === ''
							? setIn(
									root,
									[ 'delivery' ],
									object( root, '/delivery' ).without(
										'receiver_idempotency'
									)
								)
							: setIn(
									root,
									[ 'delivery', 'receiver_idempotency' ],
									idempotency.with( 'header', next )
								)
					)
				}
			/>
		</div>
	);
}
