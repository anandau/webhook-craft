/**
 * Visual builders for the payload tree and the condition groups (docs/UI_UX.md, decision
 * D43). They edit the same definition the JSON text does, through the strict JSON model, so
 * nothing they cannot show is lost: a part the builder does not understand is shown as JSON
 * text in place. Rows are moved with buttons, never by dragging. The server validates on
 * save and publish, and previews evaluate on the server.
 *
 * Drafts (text not yet accepted) are keyed by the row's place, such as
 * `payload/tree/entries/2/value`; moving or removing a row moves or forgets its drafts.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	RadioControl,
	SelectControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { FocusableButton } from '../components/FocusableButton';
import type { Catalog, OperatorInfo, TransformerInfo } from '../api/flows';
import { JsonTextField } from '../components/JsonTextField';
import { LiteralInput } from '../components/LiteralInput';
import { OptionsForm } from '../components/OptionsForm';
import { JsonObject } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { useDrafts } from './drafts';
import { PreviewNote } from './PreviewNote';
import { pointerOf, usePreviewMarks } from './trace';
import {
	itemScope,
	nodeType,
	operatorsFor,
	scopeFields,
	transformer,
	transformersFor,
	typeLabel,
} from './scope';
import type { NodeType, Scope, ScopeField } from './scope';

const KINDS = [
	'literal',
	'field',
	'template',
	'object',
	'array',
	'map',
	'filter',
] as const;

type Kind = ( typeof KINDS )[ number ];

/** Kinds offered for a condition's left and right sides. */
const OPERAND_KINDS: readonly Kind[] = [ 'field', 'literal', 'template' ];

function kindLabel( kind: Kind ): string {
	switch ( kind ) {
		case 'literal':
			return __( 'Fixed value', 'webhook-craft' );
		case 'field':
			return __( 'Field', 'webhook-craft' );
		case 'template':
			return __( 'Text with fields', 'webhook-craft' );
		case 'object':
			return __( 'Object', 'webhook-craft' );
		case 'array':
			return __( 'List', 'webhook-craft' );
		case 'map':
			return __( 'List built from each item', 'webhook-craft' );
		case 'filter':
			return __( 'Filtered list', 'webhook-craft' );
	}
}

function isKind( value: unknown ): value is Kind {
	return ( KINDS as readonly unknown[] ).includes( value );
}

function asObject( value: JsonValue | undefined ): JsonObject | null {
	return value instanceof JsonObject ? value : null;
}

function asList( value: JsonValue | undefined ): JsonValue[] {
	return Array.isArray( value ) ? value : [];
}

function swapped< T >( list: readonly T[], a: number, b: number ): T[] {
	const next = [ ...list ];
	const first = next[ a ] as T;
	next[ a ] = next[ b ] as T;
	next[ b ] = first;
	return next;
}

function fieldNode( ref: string ): JsonObject {
	return new JsonObject( [
		[ 'kind', 'field' ],
		[ 'ref', ref ],
	] );
}

function literalNode( value: JsonValue ): JsonObject {
	return new JsonObject( [
		[ 'kind', 'literal' ],
		[ 'value', value ],
	] );
}

function emptyGroup(): JsonObject {
	return new JsonObject( [
		[ 'kind', 'group' ],
		[ 'mode', 'all' ],
		[ 'children', [] ],
	] );
}

function firstField( scope: Scope, type?: string ): string {
	const fields = scopeFields( scope, '' );
	const match =
		type === undefined
			? fields[ 0 ]
			: fields.find( ( field ) => field.type === type );
	return match?.ref ?? '';
}

/**
 * A new node of a kind, with the first fitting field where it needs one.
 *
 * @param kind  Kind.
 * @param scope Scope the node is in.
 */
export function starterNode( kind: Kind, scope: Scope ): JsonObject {
	switch ( kind ) {
		case 'literal':
			return literalNode( '' );
		case 'field':
			return fieldNode( firstField( scope ) );
		case 'template':
			return new JsonObject( [
				[ 'kind', 'template' ],
				[ 'template', '' ],
			] );
		case 'object':
			return new JsonObject( [
				[ 'kind', 'object' ],
				[ 'entries', [] ],
			] );
		case 'array':
			return new JsonObject( [
				[ 'kind', 'array' ],
				[ 'items', [] ],
			] );
		case 'map':
			return new JsonObject( [
				[ 'kind', 'map' ],
				[ 'source', fieldNode( firstField( scope, 'array' ) ) ],
				[ 'body', fieldNode( 'item' ) ],
			] );
		case 'filter':
			return new JsonObject( [
				[ 'kind', 'filter' ],
				[ 'source', fieldNode( firstField( scope, 'array' ) ) ],
				[ 'condition', emptyGroup() ],
			] );
	}
}

/**
 * The drafts of a list: moving or removing a row moves or forgets the drafts typed in it.
 *
 * @param prefix Draft key of the list.
 */
function useRows( prefix: string ) {
	const drafts = useDrafts();
	return {
		moved: ( a: number, b: number ) =>
			drafts?.remap( prefix, ( index ) => {
				if ( index === a ) {
					return b;
				}
				return index === b ? a : index;
			} ),
		removed: ( removed: number ) =>
			drafts?.remap( prefix, ( index ) => {
				if ( index === removed ) {
					return null;
				}
				return index > removed ? index - 1 : index;
			} ),
		cleared: ( key: string ) => drafts?.clear( key ),
	};
}

interface RowControlsProps {
	/** What the row is, for the buttons' accessible names, such as "entry 2". */
	name: string;
	index: number;
	count: number;
	onMove: ( to: number ) => void;
	onRemove: () => void;
}

function RowControls( {
	name,
	index,
	count,
	onMove,
	onRemove,
}: RowControlsProps ) {
	return (
		<div className="webhook-craft-row-controls">
			<FocusableButton
				size="small"
				variant="tertiary"
				disabled={ index === 0 }
				label={ sprintf(
					/* translators: %s: row name, such as "entry 2". */
					__( 'Move %s up', 'webhook-craft' ),
					name
				) }
				onClick={ () => onMove( index - 1 ) }
			>
				{ __( 'Up', 'webhook-craft' ) }
			</FocusableButton>
			<FocusableButton
				size="small"
				variant="tertiary"
				disabled={ index === count - 1 }
				label={ sprintf(
					/* translators: %s: row name, such as "entry 2". */
					__( 'Move %s down', 'webhook-craft' ),
					name
				) }
				onClick={ () => onMove( index + 1 ) }
			>
				{ __( 'Down', 'webhook-craft' ) }
			</FocusableButton>
			<Button
				size="small"
				variant="tertiary"
				isDestructive
				label={ sprintf(
					/* translators: %s: row name, such as "entry 2". */
					__( 'Remove %s', 'webhook-craft' ),
					name
				) }
				onClick={ onRemove }
			>
				{ __( 'Remove', 'webhook-craft' ) }
			</Button>
		</div>
	);
}

function sensitivityLabel( sensitivity: string ): string | null {
	switch ( sensitivity ) {
		case 'standard':
			return null;
		case 'personal':
			return __( 'Personal data', 'webhook-craft' );
		case 'secret':
			return __( 'Secret', 'webhook-craft' );
		default:
			return sensitivity;
	}
}

function fieldSummary( field: ScopeField ): string {
	const parts: string[] = [
		sprintf(
			/* translators: %s: value type, such as "string". */
			__( 'Type: %s', 'webhook-craft' ),
			typeLabel( {
				type: field.type === '' ? null : field.type,
				nullable: field.nullable,
				itemType: field.itemType,
				itemSchema: field.itemSchema,
			} )
		),
	];
	const sensitivity = sensitivityLabel( field.sensitivity );
	if ( sensitivity !== null ) {
		parts.push( sensitivity );
	}
	if ( field.description !== '' ) {
		parts.push( field.description );
	}
	return parts.join( ' · ' );
}

interface FieldPickerProps {
	label: string;
	value: string;
	scope: Scope;
	onChange: ( ref: string ) => void;
	/** Placeholder entry, shown when no field is chosen. */
	placeholder?: string;
}

/**
 * The fields in scope, grouped by provider (and the current list item first), with a box
 * that narrows them by label or field ID.
 *
 * @param props             Props.
 * @param props.label
 * @param props.value
 * @param props.scope
 * @param props.onChange
 * @param props.placeholder
 */
function FieldPicker( {
	label,
	value,
	scope,
	onChange,
	placeholder,
}: FieldPickerProps ) {
	const [ search, setSearch ] = useState( '' );
	const all = scopeFields( scope, __( 'Current item', 'webhook-craft' ) );
	const needle = search.trim().toLowerCase();
	const shown = all.filter(
		( field ) =>
			needle === '' ||
			field.ref === value ||
			field.ref.toLowerCase().includes( needle ) ||
			field.label.toLowerCase().includes( needle )
	);
	const groups: string[] = [];
	for ( const field of shown ) {
		if ( ! groups.includes( field.group ) ) {
			groups.push( field.group );
		}
	}
	const current = all.find( ( field ) => field.ref === value ) ?? null;

	return (
		<div className="webhook-craft-field-picker">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="search"
				label={ sprintf(
					/* translators: %s: field picker label. */
					__( 'Search: %s', 'webhook-craft' ),
					label
				) }
				hideLabelFromVision
				placeholder={ __( 'Search fields', 'webhook-craft' ) }
				value={ search }
				onChange={ setSearch }
			/>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ label }
				value={ value }
				onChange={ ( next: string ) => {
					if ( next !== '' ) {
						onChange( next );
					}
				} }
				help={ current !== null ? fieldSummary( current ) : undefined }
			>
				{ ( current === null || placeholder !== undefined ) && (
					<option value={ current === null ? value : '' }>
						{ current === null && value !== ''
							? sprintf(
									/* translators: %s: field reference. */
									__(
										'%s (not available here)',
										'webhook-craft'
									),
									value
								)
							: ( placeholder ??
								__( 'Choose a field', 'webhook-craft' ) ) }
					</option>
				) }
				{ groups.map( ( group ) => (
					<optgroup key={ group } label={ group }>
						{ shown
							.filter( ( field ) => field.group === group )
							.map( ( field ) => (
								<option key={ field.ref } value={ field.ref }>
									{ field.label === field.ref
										? field.ref
										: `${ field.label } (${ field.ref })` }
								</option>
							) ) }
					</optgroup>
				) ) }
			</SelectControl>
		</div>
	);
}

function hasOptions( info: TransformerInfo ): boolean {
	const properties = info.optionsSchema.properties;
	return (
		typeof properties === 'object' &&
		properties !== null &&
		Object.keys( properties ).length > 0
	);
}

interface Context {
	catalog: Catalog;
	scope: Scope;
}

interface TransformChainProps extends Context {
	node: JsonObject;
	path: string;
	onChange: ( node: JsonObject ) => void;
}

/**
 * The node's transformers, applied in order. The list to add from holds only those that
 * accept what the chain produces so far; each step shows the type it turns into.
 *
 * @param props          Props.
 * @param props.node
 * @param props.path
 * @param props.catalog
 * @param props.scope
 * @param props.onChange
 */
function TransformChain( {
	node,
	path,
	catalog,
	scope,
	onChange,
}: TransformChainProps ) {
	const prefix = `${ path }/transforms`;
	const rows = useRows( prefix );
	const steps = asList( node.get( 'transforms' ) );
	const set = ( next: JsonValue[] ) =>
		onChange(
			next.length === 0
				? node.without( 'transforms' )
				: node.with( 'transforms', next )
		);
	const available = transformersFor(
		catalog,
		nodeType( node, scope, catalog )
	);

	return (
		<div className="webhook-craft-transforms">
			{ steps.length > 0 && (
				<ol className="webhook-craft-transform-list">
					{ steps.map( ( raw, index ) => {
						const step = asObject( raw );
						const id = step?.get( 'id' );
						const info =
							typeof id === 'string'
								? transformer( catalog, id )
								: null;
						const before = nodeType( node, scope, catalog, index );
						const after = nodeType(
							node,
							scope,
							catalog,
							index + 1
						);
						const name = sprintf(
							/* translators: %d: step number. */
							__( 'transformer %d', 'webhook-craft' ),
							index + 1
						);
						return (
							<li key={ index }>
								<strong>
									{ info?.label ??
										sprintf(
											/* translators: %s: transformer ID. */
											__(
												'Unknown transformer %s',
												'webhook-craft'
											),
											String( id )
										) }
								</strong>{ ' ' }
								<span className="webhook-craft-type-transition">
									{ `${ typeLabel( before ) } → ${ typeLabel( after ) }` }
								</span>
								<PreviewNote
									path={ `${ prefix }/${ index }` }
									steps={ [
										'transform.applied',
										'transform.skipped',
									] }
								/>
								<RowControls
									name={ name }
									index={ index }
									count={ steps.length }
									onMove={ ( to ) => {
										rows.moved( index, to );
										set( swapped( steps, index, to ) );
									} }
									onRemove={ () => {
										rows.removed( index );
										set(
											steps.filter(
												( _, at ) => at !== index
											)
										);
									} }
								/>
								{ step !== null &&
									info !== null &&
									hasOptions( info ) && (
										<OptionsForm
											optionsSchema={ info.optionsSchema }
											draftKey={ `${ prefix }/${ index }/options` }
											jsonLabel={ sprintf(
												/* translators: %s: transformer label. */
												__(
													'%s options (JSON)',
													'webhook-craft'
												),
												info.label
											) }
											value={
												asObject(
													step.get( 'options' )
												) ?? new JsonObject()
											}
											onChange={ ( options ) =>
												set(
													steps.map( ( entry, at ) =>
														at === index
															? step.with(
																	'options',
																	options
																)
															: entry
													)
												)
											}
										/>
									) }
							</li>
						);
					} ) }
				</ol>
			) }
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Add a transformer', 'webhook-craft' ) }
				value=""
				options={ [
					{
						value: '',
						label:
							available.length === 0
								? __(
										'None accepts this type',
										'webhook-craft'
									)
								: __( 'Choose…', 'webhook-craft' ),
					},
					...available.map( ( entry ) => ( {
						value: entry.id,
						label: entry.label,
					} ) ),
				] }
				onChange={ ( id: string ) => {
					if ( id !== '' ) {
						set( [
							...steps,
							new JsonObject( [
								[ 'id', id ],
								[ 'options', new JsonObject() ],
							] ),
						] );
					}
				} }
			/>
		</div>
	);
}

interface MissingPolicyProps {
	node: JsonObject;
	path: string;
	allowOmit: boolean;
	onChange: ( node: JsonObject ) => void;
}

/**
 * What happens when the value is missing: the flow's default, an error, null, leaving the
 * entry out (object entries only), or a default value.
 *
 * @param props           Props.
 * @param props.node
 * @param props.path
 * @param props.allowOmit
 * @param props.onChange
 */
function MissingPolicy( {
	node,
	path,
	allowOmit,
	onChange,
}: MissingPolicyProps ) {
	const drafts = useDrafts();
	const policy = node.get( 'on_missing' );
	const current = typeof policy === 'string' ? policy : '';
	const options: Array< { value: string; label: string } > = [
		{ value: '', label: __( 'Flow default', 'webhook-craft' ) },
		{ value: 'error', label: __( 'Stop with an error', 'webhook-craft' ) },
		{ value: 'null', label: __( 'Send null', 'webhook-craft' ) },
	];
	if ( allowOmit || current === 'omit' ) {
		options.push( {
			value: 'omit',
			label: __( 'Leave this entry out', 'webhook-craft' ),
		} );
	}
	options.push( {
		value: 'default',
		label: __( 'Use a default value', 'webhook-craft' ),
	} );

	return (
		<div className="webhook-craft-missing">
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'When the value is missing', 'webhook-craft' ) }
				value={ current }
				options={ options }
				onChange={ ( next: string ) => {
					drafts?.clear( `${ path }/default_value` );
					let updated =
						next === ''
							? node.without( 'on_missing' )
							: node.with( 'on_missing', next );
					updated =
						next === 'default'
							? updated.with(
									'default_value',
									node.get( 'default_value' ) ?? ''
								)
							: updated.without( 'default_value' );
					onChange( updated );
				} }
			/>
			{ current === 'default' && (
				<LiteralInput
					label={ __( 'Default value', 'webhook-craft' ) }
					path={ `${ path }/default_value` }
					value={ node.get( 'default_value' ) ?? null }
					onChange={ ( value ) =>
						onChange( node.with( 'default_value', value ) )
					}
				/>
			) }
		</div>
	);
}

interface NodeEditorProps extends Context {
	label: string;
	value: JsonValue;
	path: string;
	onChange: ( value: JsonValue ) => void;
	/** The kinds offered; all when omitted. */
	kinds?: readonly Kind[];
	/** Whether "leave this entry out" is offered: object entries only. */
	allowOmit?: boolean;
}

/**
 * One node of the tree: its kind, its own settings, its transformers and its missing-value
 * policy. A node the builder does not understand is shown as JSON text.
 *
 * @param props           Props.
 * @param props.label
 * @param props.value
 * @param props.path
 * @param props.onChange
 * @param props.catalog
 * @param props.scope
 * @param props.kinds
 * @param props.allowOmit
 */
export function NodeEditor( {
	label,
	value,
	path,
	onChange,
	catalog,
	scope,
	kinds = KINDS,
	allowOmit = false,
}: NodeEditorProps ) {
	const drafts = useDrafts();
	const node = asObject( value );
	const kind = node?.get( 'kind' );

	if ( node === null || ! isKind( kind ) ) {
		return (
			<JsonTextField
				draftKey={ path }
				label={ sprintf(
					/* translators: %s: node label. */
					__( '%s (JSON)', 'webhook-craft' ),
					label
				) }
				help={ __(
					'The builder cannot show this part, so it is edited as JSON.',
					'webhook-craft'
				) }
				value={ value }
				onChange={ onChange }
			/>
		);
	}

	const offered = kinds.includes( kind ) ? kinds : [ ...kinds, kind ];
	const type = nodeType( node, scope, catalog );
	const transforms = asList( node.get( 'transforms' ) ).length;
	const context = { catalog, scope };

	return (
		<fieldset className="webhook-craft-node">
			<legend>{ label }</legend>
			<div className="webhook-craft-node-head">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ sprintf(
						/* translators: %s: node label. */
						__( '%s: source', 'webhook-craft' ),
						label
					) }
					value={ kind }
					options={ offered.map( ( entry ) => ( {
						value: entry,
						label: kindLabel( entry ),
					} ) ) }
					onChange={ ( next: string ) => {
						if ( isKind( next ) && next !== kind ) {
							drafts?.clear( path );
							onChange( starterNode( next, scope ) );
						}
					} }
				/>
				<span className="webhook-craft-node-type">
					{ transforms > 0
						? sprintf(
								/* translators: 1: output type, 2: number of transformers. */
								_n(
									'Produces %1$s (%2$d transformer)',
									'Produces %1$s (%2$d transformers)',
									transforms,
									'webhook-craft'
								),
								typeLabel( type ),
								transforms
							)
						: sprintf(
								/* translators: %s: output type. */
								__( 'Produces %s', 'webhook-craft' ),
								typeLabel( type )
							) }
				</span>
			</div>
			<PreviewNote
				path={ path }
				steps={ [
					'node.evaluated',
					'missing.policy',
					'collection.iterated',
				] }
			/>
			<NodeBody
				node={ node }
				kind={ kind }
				label={ label }
				path={ path }
				onChange={ onChange }
				{ ...context }
			/>
			<div className="webhook-craft-node-extras">
				<TransformChain
					node={ node }
					path={ path }
					onChange={ onChange }
					{ ...context }
				/>
				<MissingPolicy
					node={ node }
					path={ path }
					allowOmit={ allowOmit }
					onChange={ onChange }
				/>
			</div>
		</fieldset>
	);
}

interface NodeBodyProps extends Context {
	node: JsonObject;
	kind: Kind;
	label: string;
	path: string;
	onChange: ( node: JsonObject ) => void;
}

function NodeBody( {
	node,
	kind,
	label,
	path,
	onChange,
	catalog,
	scope,
}: NodeBodyProps ) {
	const context = { catalog, scope };
	switch ( kind ) {
		case 'literal':
			return (
				<LiteralInput
					label={ sprintf(
						/* translators: %s: node label. */
						__( '%s: value', 'webhook-craft' ),
						label
					) }
					path={ `${ path }/value` }
					value={ node.get( 'value' ) ?? null }
					onChange={ ( next ) =>
						onChange( node.with( 'value', next ) )
					}
				/>
			);
		case 'field': {
			const ref = node.get( 'ref' );
			return (
				<FieldPicker
					label={ sprintf(
						/* translators: %s: node label. */
						__( '%s: field', 'webhook-craft' ),
						label
					) }
					value={ typeof ref === 'string' ? ref : '' }
					scope={ scope }
					onChange={ ( next ) =>
						onChange( node.with( 'ref', next ) )
					}
				/>
			);
		}
		case 'template': {
			const template = node.get( 'template' );
			const textValue = typeof template === 'string' ? template : '';
			return (
				<div className="webhook-craft-template">
					<TextareaControl
						__nextHasNoMarginBottom
						rows={ 2 }
						label={ sprintf(
							/* translators: %s: node label. */
							__( '%s: text', 'webhook-craft' ),
							label
						) }
						help={ __(
							'Fields are written as {{field.id}}. Line breaks are kept.',
							'webhook-craft'
						) }
						value={ textValue }
						onChange={ ( next: string ) =>
							onChange( node.with( 'template', next ) )
						}
					/>
					<FieldPicker
						label={ sprintf(
							/* translators: %s: node label. */
							__( '%s: insert a field', 'webhook-craft' ),
							label
						) }
						value=""
						placeholder={ __( 'Choose…', 'webhook-craft' ) }
						scope={ scope }
						onChange={ ( ref ) =>
							onChange(
								node.with(
									'template',
									`${ textValue }{{${ ref }}}`
								)
							)
						}
					/>
				</div>
			);
		}
		case 'object':
			return (
				<ObjectEntries
					node={ node }
					path={ path }
					onChange={ onChange }
					{ ...context }
				/>
			);
		case 'array':
			return (
				<ArrayItems
					node={ node }
					path={ path }
					onChange={ onChange }
					{ ...context }
				/>
			);
		case 'map':
		case 'filter': {
			const source = node.get( 'source' ) ?? null;
			const sourceNode = asObject( source );
			const inner = itemScope(
				scope,
				sourceNode !== null
					? nodeType( sourceNode, scope, catalog )
					: {
							type: null,
							nullable: false,
							itemType: null,
							itemSchema: null,
						}
			);
			return (
				<div className="webhook-craft-nested">
					<NodeEditor
						label={ __( 'Source list', 'webhook-craft' ) }
						value={ source }
						path={ `${ path }/source` }
						onChange={ ( next ) =>
							onChange( node.with( 'source', next ) )
						}
						{ ...context }
					/>
					{ kind === 'map' ? (
						<NodeEditor
							label={ __( 'Each item becomes', 'webhook-craft' ) }
							value={ node.get( 'body' ) ?? null }
							path={ `${ path }/body` }
							onChange={ ( next ) =>
								onChange( node.with( 'body', next ) )
							}
							catalog={ catalog }
							scope={ inner }
						/>
					) : (
						<GroupEditor
							label={ __(
								'Keep the items where',
								'webhook-craft'
							) }
							value={ node.get( 'condition' ) ?? null }
							path={ `${ path }/condition` }
							onChange={ ( next ) =>
								onChange( node.with( 'condition', next ) )
							}
							catalog={ catalog }
							scope={ inner }
						/>
					) }
				</div>
			);
		}
	}
	return null;
}

/**
 * One line that says what a node sends, for a folded entry.
 *
 * @param value   Node.
 * @param scope   Fields in scope.
 * @param catalog Catalog.
 */
/**
 * Whether a node reads a field marked as personal data.
 *
 * @param value Node.
 * @param scope Scope.
 */
function isPersonal( value: JsonValue, scope: Scope ): boolean {
	const node = asObject( value );
	if ( node?.get( 'kind' ) !== 'field' ) {
		return false;
	}
	const ref = node.get( 'ref' );
	return scopeFields( scope, '' ).some(
		( entry ) => entry.ref === ref && entry.sensitivity === 'personal'
	);
}

function nodeSummary(
	value: JsonValue,
	scope: Scope,
	catalog: Catalog
): string {
	const node = asObject( value );
	const kind = node?.get( 'kind' );
	if ( node === null || ! isKind( kind ) ) {
		return __( 'Edited as JSON', 'webhook-craft' );
	}
	let what: string;
	switch ( kind ) {
		case 'field': {
			const ref = node.get( 'ref' );
			const field = scopeFields( scope, '' ).find(
				( entry ) => entry.ref === ref
			);
			what =
				field === undefined
					? String( ref )
					: `${ field.label } (${ field.ref })`;
			break;
		}
		case 'literal':
			what = sprintf(
				/* translators: %s: fixed value. */
				__( 'Fixed value %s', 'webhook-craft' ),
				JSON.stringify( node.get( 'value' ) ?? null ) ?? ''
			);
			break;
		case 'template': {
			const template = node.get( 'template' );
			what = typeof template === 'string' ? `“${ template }”` : '';
			break;
		}
		case 'object':
			what = sprintf(
				/* translators: %d: number of entries. */
				_n(
					'Object with %d entry',
					'Object with %d entries',
					asList( node.get( 'entries' ) ).length,
					'webhook-craft'
				),
				asList( node.get( 'entries' ) ).length
			);
			break;
		default:
			what = kindLabel( kind );
	}
	// Each step by name, in order: "→ Trim whitespace → Lowercase".
	const steps = asList( node.get( 'transforms' ) )
		.map( ( step ) => {
			const id = asObject( step )?.get( 'id' );
			return typeof id === 'string'
				? ( transformer( catalog, id )?.label ?? id )
				: __( 'unknown step', 'webhook-craft' );
		} )
		.map( ( label ) => `→ ${ label }` )
		.join( ' ' );

	return [
		steps === '' ? what : `${ what } ${ steps }`,
		typeLabel( nodeType( node, scope, catalog ) ),
	]
		.filter( ( part ) => part !== '' )
		.join( ' · ' );
}

function ObjectEntries( {
	node,
	path,
	onChange,
	catalog,
	scope,
}: Omit< NodeBodyProps, 'kind' | 'label' > ) {
	const prefix = `${ path }/entries`;
	const rows = useRows( prefix );
	const drafts = useDrafts();
	const marks = usePreviewMarks();
	const entries = asList( node.get( 'entries' ) );
	const set = ( next: JsonValue[] ) =>
		onChange( node.with( 'entries', next ) );
	const keys = entries.map( ( entry ) => asObject( entry )?.get( 'key' ) );
	// The payload's own fields, and any long object, open folded as one card per entry.
	// New entries open unfolded.
	const [ folded, setFolded ] = useState< ReadonlySet< number > >( () =>
		path === 'payload/tree' || entries.length > 3
			? new Set( entries.map( ( _, index ) => index ) )
			: new Set()
	);
	const fold = ( index: number, value: boolean ) =>
		setFolded( ( previous ) => {
			const next = new Set( previous );
			if ( value ) {
				next.add( index );
			} else {
				next.delete( index );
			}
			return next;
		} );
	const moveFold = ( map: ( index: number ) => number | null ) =>
		setFolded(
			( previous ) =>
				new Set(
					Array.from( previous )
						.map( map )
						.filter( ( index ): index is number => index !== null )
				)
		);

	return (
		<div className="webhook-craft-entries">
			{ entries.length === 0 && (
				<p>
					{ __( 'This object has no entries yet.', 'webhook-craft' ) }
				</p>
			) }
			{ entries.map( ( raw, index ) => {
				const entry = asObject( raw );
				const key = entry?.get( 'key' );
				const keyText = typeof key === 'string' ? key : '';
				const name =
					keyText === ''
						? sprintf(
								/* translators: %d: entry number. */
								__( 'entry %d', 'webhook-craft' ),
								index + 1
							)
						: keyText;
				const duplicate =
					keyText !== '' &&
					keys.findIndex( ( other ) => other === keyText ) !== index;
				// A card opens by itself when it holds an invalid value or the step a preview
				// failed at, so neither is hidden.
				const isFolded =
					folded.has( index ) &&
					! (
						drafts?.invalidUnder( `${ prefix }/${ index }` ) ??
						false
					) &&
					( marks === null ||
						marks.errorsIn( pointerOf( `${ prefix }/${ index }` ) )
							.length === 0 );
				const value = entry?.get( 'value' );
				if ( isFolded ) {
					return (
						<div
							className="webhook-craft-entry is-folded"
							key={ index }
						>
							<div className="webhook-craft-entry-summary">
								<strong>
									<code>{ name }</code>
								</strong>
								<span>
									{ nodeSummary(
										value ?? null,
										scope,
										catalog
									) }
								</span>
								{ isPersonal( value ?? null, scope ) && (
									<span className="webhook-craft-badge">
										{ __(
											'Personal data',
											'webhook-craft'
										) }
									</span>
								) }
							</div>
							<FocusableButton
								size="small"
								variant="secondary"
								aria-expanded={ false }
								label={ sprintf(
									/* translators: %s: entry name. */
									__( 'Edit %s', 'webhook-craft' ),
									name
								) }
								onClick={ () => fold( index, false ) }
							>
								{ __( 'Edit', 'webhook-craft' ) }
							</FocusableButton>
						</div>
					);
				}
				return (
					<div className="webhook-craft-entry" key={ index }>
						<div className="webhook-craft-entry-head">
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ sprintf(
									/* translators: %d: entry number. */
									__( 'Key of entry %d', 'webhook-craft' ),
									index + 1
								) }
								help={
									duplicate
										? __(
												'Another entry already uses this key.',
												'webhook-craft'
											)
										: undefined
								}
								value={ keyText }
								onChange={ ( next: string ) =>
									set(
										entries.map( ( other, at ) =>
											at === index && entry !== null
												? entry.with( 'key', next )
												: other
										)
									)
								}
							/>
							<RowControls
								name={ name }
								index={ index }
								count={ entries.length }
								onMove={ ( to ) => {
									rows.moved( index, to );
									moveFold( ( at ) => {
										if ( at === index ) {
											return to;
										}
										return at === to ? index : at;
									} );
									set( swapped( entries, index, to ) );
								} }
								onRemove={ () => {
									rows.removed( index );
									moveFold( ( at ) => {
										if ( at === index ) {
											return null;
										}
										return at > index ? at - 1 : at;
									} );
									set(
										entries.filter(
											( _, at ) => at !== index
										)
									);
								} }
							/>
							<FocusableButton
								size="small"
								variant="tertiary"
								aria-expanded
								label={ sprintf(
									/* translators: %s: entry name. The name must begin with the visible "Done" (WCAG 2.5.3). */
									__( 'Done with %s', 'webhook-craft' ),
									name
								) }
								onClick={ () => fold( index, true ) }
							>
								{ __( 'Done', 'webhook-craft' ) }
							</FocusableButton>
						</div>
						{ entry === null ? (
							<JsonTextField
								draftKey={ `${ prefix }/${ index }` }
								label={ sprintf(
									/* translators: %s: entry name. */
									__( '%s (JSON)', 'webhook-craft' ),
									name
								) }
								value={ raw }
								onChange={ ( next ) =>
									set(
										entries.map( ( other, at ) =>
											at === index ? next : other
										)
									)
								}
							/>
						) : (
							<NodeEditor
								label={ name }
								value={ entry.get( 'value' ) ?? null }
								path={ `${ prefix }/${ index }/value` }
								allowOmit
								onChange={ ( next ) =>
									set(
										entries.map( ( other, at ) =>
											at === index
												? entry.with( 'value', next )
												: other
										)
									)
								}
								catalog={ catalog }
								scope={ scope }
							/>
						) }
					</div>
				);
			} ) }
			<Button
				variant="secondary"
				onClick={ () =>
					set( [
						...entries,
						new JsonObject( [
							[ 'key', '' ],
							[ 'value', starterNode( 'field', scope ) ],
						] ),
					] )
				}
			>
				{ __( 'Add entry', 'webhook-craft' ) }
			</Button>
		</div>
	);
}

function ArrayItems( {
	node,
	path,
	onChange,
	catalog,
	scope,
}: Omit< NodeBodyProps, 'kind' | 'label' > ) {
	const prefix = `${ path }/items`;
	const rows = useRows( prefix );
	const items = asList( node.get( 'items' ) );
	const set = ( next: JsonValue[] ) => onChange( node.with( 'items', next ) );

	return (
		<div className="webhook-craft-entries">
			{ items.length === 0 && (
				<p>{ __( 'This list has no items yet.', 'webhook-craft' ) }</p>
			) }
			{ items.map( ( item, index ) => {
				const name = sprintf(
					/* translators: %d: item number. */
					__( 'item %d', 'webhook-craft' ),
					index + 1
				);
				return (
					<div className="webhook-craft-entry" key={ index }>
						<RowControls
							name={ name }
							index={ index }
							count={ items.length }
							onMove={ ( to ) => {
								rows.moved( index, to );
								set( swapped( items, index, to ) );
							} }
							onRemove={ () => {
								rows.removed( index );
								set(
									items.filter( ( _, at ) => at !== index )
								);
							} }
						/>
						<NodeEditor
							label={ name }
							value={ item }
							path={ `${ prefix }/${ index }` }
							onChange={ ( next ) =>
								set(
									items.map( ( other, at ) =>
										at === index ? next : other
									)
								)
							}
							catalog={ catalog }
							scope={ scope }
						/>
					</div>
				);
			} ) }
			<Button
				variant="secondary"
				onClick={ () =>
					set( [ ...items, starterNode( 'field', scope ) ] )
				}
			>
				{ __( 'Add item', 'webhook-craft' ) }
			</Button>
		</div>
	);
}

function operator( catalog: Catalog, id: string ): OperatorInfo | null {
	return catalog.operators.find( ( entry ) => entry.id === id ) ?? null;
}

function rightHint( info: OperatorInfo, left: NodeType ): string {
	switch ( info.relation ) {
		case 'same_type':
			return sprintf(
				/* translators: %s: value type. */
				__( 'Expects %s, like the left side.', 'webhook-craft' ),
				typeLabel( { ...left, nullable: false } )
			);
		case 'element_of':
			return __(
				'Expects a list of values, such as ["processing","completed"].',
				'webhook-craft'
			);
		default:
			return info.rightTypes.length > 0
				? sprintf(
						/* translators: %s: value types. */
						__( 'Expects %s.', 'webhook-craft' ),
						info.rightTypes.join( ', ' )
					)
				: '';
	}
}

/**
 * A new rule on the first field in scope, with the first operator that fits it.
 *
 * @param catalog Catalog.
 * @param scope   Scope.
 */
function starterRule( catalog: Catalog, scope: Scope ): JsonObject {
	const left = starterNode( 'field', scope );
	const first = operatorsFor(
		catalog,
		nodeType( left, scope, catalog )
	)[ 0 ];
	const rule = new JsonObject( [
		[ 'kind', 'rule' ],
		[ 'left', left ],
		[ 'operator', first?.id ?? '' ],
	] );
	return first === undefined || first.relation === 'none'
		? rule
		: rule.with( 'right', literalNode( '' ) );
}

interface RuleEditorProps extends Context {
	rule: JsonObject;
	name: string;
	path: string;
	onChange: ( rule: JsonObject ) => void;
}

function RuleEditor( {
	rule,
	name,
	path,
	onChange,
	catalog,
	scope,
}: RuleEditorProps ) {
	const drafts = useDrafts();
	const left = rule.get( 'left' ) ?? null;
	const leftNode = asObject( left );
	const leftType =
		leftNode !== null
			? nodeType( leftNode, scope, catalog )
			: { type: null, nullable: false, itemType: null, itemSchema: null };
	const id = rule.get( 'operator' );
	const current = typeof id === 'string' ? id : '';
	const info = operator( catalog, current );
	const fitting = operatorsFor( catalog, leftType );
	const offered =
		info === null || fitting.includes( info )
			? fitting
			: [ ...fitting, info ];
	const context = { catalog, scope };

	return (
		<div className="webhook-craft-rule">
			<PreviewNote
				path={ path }
				steps={ [ 'condition.rule', 'condition.skipped' ] }
			/>
			<NodeEditor
				label={ sprintf(
					/* translators: %s: rule name. */
					__( '%s: value to check', 'webhook-craft' ),
					name
				) }
				value={ left }
				path={ `${ path }/left` }
				kinds={ OPERAND_KINDS }
				onChange={ ( next ) => onChange( rule.with( 'left', next ) ) }
				{ ...context }
			/>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: rule name. */
					__( '%s: comparison', 'webhook-craft' ),
					name
				) }
				value={ current }
				options={ [
					...( info === null
						? [
								{
									value: current,
									label:
										current === ''
											? __( 'Choose…', 'webhook-craft' )
											: sprintf(
													/* translators: %s: operator ID. */
													__(
														'Unknown comparison %s',
														'webhook-craft'
													),
													current
												),
								},
							]
						: [] ),
					...offered.map( ( entry ) => ( {
						value: entry.id,
						label: entry.label,
					} ) ),
				] }
				onChange={ ( next: string ) => {
					const chosen = operator( catalog, next );
					if ( chosen === null ) {
						return;
					}
					let updated = rule.with( 'operator', next );
					if ( chosen.relation === 'none' ) {
						drafts?.clear( `${ path }/right` );
						updated = updated.without( 'right' );
					} else if ( ! rule.has( 'right' ) ) {
						updated = updated.with(
							'right',
							literalNode(
								chosen.relation === 'element_of' ? [] : ''
							)
						);
					}
					onChange( updated );
				} }
			/>
			{ info !== null && info.relation !== 'none' && (
				<>
					<p className="webhook-craft-hint">
						{ rightHint( info, leftType ) }
					</p>
					<NodeEditor
						label={ sprintf(
							/* translators: %s: rule name. */
							__( '%s: compare with', 'webhook-craft' ),
							name
						) }
						value={ rule.get( 'right' ) ?? null }
						path={ `${ path }/right` }
						kinds={ OPERAND_KINDS }
						onChange={ ( next ) =>
							onChange( rule.with( 'right', next ) )
						}
						{ ...context }
					/>
				</>
			) }
		</div>
	);
}

interface GroupEditorProps extends Context {
	label: string;
	value: JsonValue;
	path: string;
	onChange: ( value: JsonValue ) => void;
}

/**
 * A condition group: ALL or ANY of its rules and nested groups. A group must hold at least
 * one rule or group before the flow can be published.
 *
 * @param props          Props.
 * @param props.label
 * @param props.value
 * @param props.path
 * @param props.onChange
 * @param props.catalog
 * @param props.scope
 */
export function GroupEditor( {
	label,
	value,
	path,
	onChange,
	catalog,
	scope,
}: GroupEditorProps ) {
	const prefix = `${ path }/children`;
	const rows = useRows( prefix );
	const group = asObject( value );

	if ( group === null || group.get( 'kind' ) !== 'group' ) {
		return (
			<JsonTextField
				draftKey={ path }
				label={ sprintf(
					/* translators: %s: group label. */
					__( '%s (JSON)', 'webhook-craft' ),
					label
				) }
				help={ __(
					'The builder cannot show this part, so it is edited as JSON.',
					'webhook-craft'
				) }
				value={ value }
				onChange={ onChange }
			/>
		);
	}

	const children = asList( group.get( 'children' ) );
	const mode = group.get( 'mode' );
	const set = ( next: JsonValue[] ) =>
		onChange( group.with( 'children', next ) );
	const context = { catalog, scope };

	return (
		<fieldset className="webhook-craft-group">
			<legend>{ label }</legend>
			<PreviewNote
				path={ path }
				steps={ [
					'conditions.evaluated',
					'condition.group',
					'condition.skipped',
				] }
			/>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %s: group label. */
					__( '%s: match', 'webhook-craft' ),
					label
				) }
				value={ mode === 'any' ? 'any' : 'all' }
				options={ [
					{
						value: 'all',
						label: __( 'All of these are true', 'webhook-craft' ),
					},
					{
						value: 'any',
						label: __(
							'Any one of these is true',
							'webhook-craft'
						),
					},
				] }
				onChange={ ( next: string ) =>
					onChange( group.with( 'mode', next ) )
				}
			/>
			{ children.length === 0 && (
				<p className="webhook-craft-hint">
					{ __(
						'Add at least one rule or group: an empty group cannot be published.',
						'webhook-craft'
					) }
				</p>
			) }
			{ children.map( ( raw, index ) => {
				const child = asObject( raw );
				const isGroup = child?.get( 'kind' ) === 'group';
				const name = isGroup
					? sprintf(
							/* translators: %d: position in the group. */
							__( 'group %d', 'webhook-craft' ),
							index + 1
						)
					: sprintf(
							/* translators: %d: position in the group. */
							__( 'rule %d', 'webhook-craft' ),
							index + 1
						);
				const replace = ( next: JsonValue ) =>
					set(
						children.map( ( other, at ) =>
							at === index ? next : other
						)
					);
				return (
					<div className="webhook-craft-group-child" key={ index }>
						<RowControls
							name={ name }
							index={ index }
							count={ children.length }
							onMove={ ( to ) => {
								rows.moved( index, to );
								set( swapped( children, index, to ) );
							} }
							onRemove={ () => {
								rows.removed( index );
								set(
									children.filter( ( _, at ) => at !== index )
								);
							} }
						/>
						{ child !== null && child.get( 'kind' ) === 'rule' ? (
							<RuleEditor
								rule={ child }
								name={
									name.charAt( 0 ).toUpperCase() +
									name.slice( 1 )
								}
								path={ `${ prefix }/${ index }` }
								onChange={ replace }
								{ ...context }
							/>
						) : (
							<GroupEditor
								label={
									name.charAt( 0 ).toUpperCase() +
									name.slice( 1 )
								}
								value={ raw }
								path={ `${ prefix }/${ index }` }
								onChange={ replace }
								{ ...context }
							/>
						) }
					</div>
				);
			} ) }
			<div className="webhook-craft-group-actions">
				<Button
					variant="secondary"
					onClick={ () =>
						set( [ ...children, starterRule( catalog, scope ) ] )
					}
				>
					{ sprintf(
						/* translators: %s: group label. */
						__( 'Add rule to %s', 'webhook-craft' ),
						label.toLowerCase()
					) }
				</Button>
				<Button
					variant="tertiary"
					onClick={ () => set( [ ...children, emptyGroup() ] ) }
				>
					{ sprintf(
						/* translators: %s: group label. */
						__( 'Add group to %s', 'webhook-craft' ),
						label.toLowerCase()
					) }
				</Button>
			</div>
		</fieldset>
	);
}

interface ConditionsBuilderProps extends Context {
	value: JsonValue;
	onChange: ( value: JsonValue ) => void;
	/**
	 * Where the rules are kept while "every event" is chosen. The editor passes its own, so
	 * they survive leaving the section or the JSON view; without one, they last while the
	 * builder is shown.
	 */
	remembered?: { current: JsonValue };
}

/**
 * The flow's conditions: none (every event sends), or a group of rules.
 *
 * @param props            Props.
 * @param props.value
 * @param props.onChange
 * @param props.catalog
 * @param props.scope
 * @param props.remembered
 */
export function ConditionsBuilder( {
	value,
	onChange,
	catalog,
	scope,
	remembered,
}: ConditionsBuilderProps ) {
	const drafts = useDrafts();
	// Switching to "every event" and back restores the rules, until the editor reloads.
	const local = useRef< JsonValue >( null );
	const kept = remembered ?? local;
	const every = value === null;

	return (
		<div className="webhook-craft-conditions">
			<RadioControl
				label={ __( 'Which events send?', 'webhook-craft' ) }
				selected={ every ? 'every' : 'match' }
				// Option descriptions need WordPress 6.7; the help line works on the 6.6 floor.
				help={
					every
						? __(
								'Every event of the trigger sends.',
								'webhook-craft'
							)
						: __(
								'Events that do not match are skipped, and no delivery is made.',
								'webhook-craft'
							)
				}
				options={ [
					{
						value: 'every',
						label: __( 'Every event', 'webhook-craft' ),
					},
					{
						value: 'match',
						label: __(
							'Only events that match conditions',
							'webhook-craft'
						),
					},
				] }
				onChange={ ( next: string ) => {
					if ( next === 'every' && ! every ) {
						kept.current = value;
						drafts?.clear( 'conditions/tree' );
						onChange( null );
					} else if ( next === 'match' && every ) {
						onChange(
							kept.current ??
								emptyGroup().with( 'children', [
									starterRule( catalog, scope ),
								] )
						);
					}
				} }
			/>
			{ ! every && (
				<GroupEditor
					label={ __( 'Send only when', 'webhook-craft' ) }
					value={ value }
					path="conditions/tree"
					onChange={ onChange }
					catalog={ catalog }
					scope={ scope }
				/>
			) }
		</div>
	);
}

interface QueryBuilderProps extends Context {
	value: JsonValue;
	onChange: ( value: JsonValue ) => void;
}

/** Kinds offered for a query parameter's value. */
const QUERY_KINDS: readonly Kind[] = [ 'literal', 'field', 'template' ];

/**
 * The query parameters: one row per parameter, with its key and a value from a fixed value,
 * a field or text with fields. A list the builder cannot show is edited as JSON.
 *
 * @param props          Props.
 * @param props.value
 * @param props.onChange
 * @param props.catalog
 * @param props.scope
 */
export function QueryBuilder( {
	value,
	onChange,
	catalog,
	scope,
}: QueryBuilderProps ) {
	const drafts = useDrafts();
	const entries = Array.isArray( value ) ? value : null;
	const readable =
		entries !== null &&
		entries.every( ( entry ) => {
			const row = asObject( entry );
			return row !== null && typeof row.get( 'key' ) === 'string';
		} );

	if ( entries === null || ! readable ) {
		return (
			<JsonTextField
				draftKey="destination/query"
				label={ __( 'Query (JSON)', 'webhook-craft' ) }
				help={ __(
					'The builder cannot show these parameters, so they are edited as JSON: a list of { "key": …, "value": … } entries.',
					'webhook-craft'
				) }
				value={ value }
				rows={ 6 }
				accept={ ( next ) =>
					Array.isArray( next )
						? null
						: __(
								'The query must be a list, such as [].',
								'webhook-craft'
							)
				}
				onChange={ onChange }
			/>
		);
	}

	const rows = entries.map( ( entry ) => asObject( entry ) as JsonObject );
	const replace = ( index: number, row: JsonObject ) =>
		onChange( rows.map( ( item, at ) => ( at === index ? row : item ) ) );

	return (
		<div className="webhook-craft-query">
			{ rows.length === 0 && (
				<p className="description">
					{ __(
						'No query parameters. Add one to put a value in the address, such as ?source=shop.',
						'webhook-craft'
					) }
				</p>
			) }
			{ rows.map( ( row, index ) => {
				const key = row.get( 'key' ) as string;
				const label = sprintf(
					/* translators: %d: parameter number. */
					__( 'Query parameter %d', 'webhook-craft' ),
					index + 1
				);
				return (
					<fieldset className="webhook-craft-node" key={ index }>
						<legend>{ key === '' ? label : key }</legend>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ sprintf(
								/* translators: %s: parameter label. */
								__( '%s: name', 'webhook-craft' ),
								label
							) }
							value={ key }
							onChange={ ( next: string ) =>
								replace( index, row.with( 'key', next ) )
							}
						/>
						<NodeEditor
							label={ sprintf(
								/* translators: %s: parameter label. */
								__( '%s: value', 'webhook-craft' ),
								label
							) }
							value={ row.get( 'value' ) ?? null }
							path={ `destination/query/${ index }` }
							kinds={ QUERY_KINDS }
							catalog={ catalog }
							scope={ scope }
							onChange={ ( next ) =>
								replace( index, row.with( 'value', next ) )
							}
						/>
						<Button
							variant="tertiary"
							isDestructive
							onClick={ () => {
								drafts?.remap( 'destination/query', ( at ) => {
									if ( at === index ) {
										return null;
									}
									return at > index ? at - 1 : at;
								} );
								onChange(
									rows.filter( ( _row, at ) => at !== index )
								);
							} }
						>
							{ sprintf(
								/* translators: %s: parameter label. */
								__( 'Remove %s', 'webhook-craft' ),
								key === '' ? label : key
							) }
						</Button>
					</fieldset>
				);
			} ) }
			<Button
				variant="secondary"
				onClick={ () =>
					onChange( [
						...rows,
						new JsonObject( [
							[ 'key', '' ],
							[ 'value', starterNode( 'literal', scope ) ],
						] ),
					] )
				}
			>
				{ __( 'Add query parameter', 'webhook-craft' ) }
			</Button>
		</div>
	);
}

interface PayloadBuilderProps extends Context {
	value: JsonValue;
	onChange: ( value: JsonValue ) => void;
}

/**
 * The payload tree, from its root node.
 *
 * @param props          Props.
 * @param props.value
 * @param props.onChange
 * @param props.catalog
 * @param props.scope
 */
export function PayloadBuilder( {
	value,
	onChange,
	catalog,
	scope,
}: PayloadBuilderProps ) {
	return (
		<NodeEditor
			label={ __( 'Payload', 'webhook-craft' ) }
			value={ value }
			path="payload/tree"
			onChange={ onChange }
			catalog={ catalog }
			scope={ scope }
		/>
	);
}
