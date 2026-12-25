/**
 * WordPress dependencies
 */
import {
	Button,
	Dropdown,
	DropdownMenu,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { chevronDown } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import type { Client, ErrorDetail } from '../api/client';
import { ApiError } from '../api/client';
import { flowAction, getFlow, preview, saveFlow } from '../api/flows';
import type { Capabilities } from '../boot';
import type {
	Catalog,
	FlowDetail,
	FlowSummary,
	PreviewResult,
} from '../api/flows';
import { IssueList } from '../components/IssueList';
import { BuilderOrJson } from '../components/BuilderOrJson';
import { JsonObject, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { failureMessage } from '../messages';
import { navigate, useLeaveGuard } from '../router';
import {
	DraftsContext,
	invalidKeys,
	withDraft,
	remapDrafts,
	withoutDrafts,
} from '../editor/drafts';
import type { Draft, Drafts } from '../editor/drafts';
import { DeliveryTab, DestinationTab, TriggerTab } from '../editor/tabs';
import {
	issuesByTab,
	TABS,
	tabOf,
	readDefinition,
	starterDefinition,
	text as textAt,
} from '../editor/model';
import { ConditionsBuilder, PayloadBuilder } from '../editor/builders';
import { rootScope } from '../editor/scope';
import { PreviewMarksContext, previewMarks } from '../editor/trace';
import { SamplePreviewContext } from '../editor/stepValues';
import type { SamplePreview } from '../editor/stepValues';
import { payloadPreviewDefinition } from '../editor/wizard';
import type { PreviewMarks } from '../editor/trace';
import type { TabName } from '../editor/model';
import { PreviewPanel } from './PreviewPanel';
import type { AssistantSetup } from './FlowsList';
import { FieldAssistantContext } from '../assistant/context';
import type { FieldAssistant } from '../assistant/context';
import { sectionSummaries, sectionTitle } from '../editor/sections';
import {
	DiscardConfirm,
	ReviewEdits,
	RevisionView,
	RevisionsPanel,
} from '../editor/Versions';
import { timeLabel } from '../labels';

interface Props {
	client: Client;
	catalog: Catalog;
	capabilities: Capabilities;
	id: number;
	/** Whether to open the preview and test panel at once, as the add-flow wizard asks. */
	openTest?: boolean;
	/** Offers Ask AI on payload fields; null when the assistant is not ready. */
	assistant?: AssistantSetup | null;
}

type Dialog =
	| { kind: 'review' }
	| { kind: 'revisions' }
	| { kind: 'revision'; id: number }
	| { kind: 'discard' };

interface Loaded {
	flow: FlowDetail;
	/** The definition as the editor holds it; null when the stored text is not readable here. */
	root: JsonObject | null;
	/** Compact text of the definition last read or saved, to tell whether there are changes. */
	saved: string;
	/** The name as typed; `flow.name` is the stored name. */
	name: string;
}

function load( flow: FlowDetail, catalog: Catalog ): Loaded {
	const root =
		flow.definition === null
			? starterDefinition( catalog )
			: readDefinition( flow.definition );

	return {
		flow,
		root,
		// A new flow's starting definition counts as saved: nothing the user did is unsaved yet.
		saved: root === null ? '' : stringifyJson( root ),
		name: flow.name,
	};
}

export function FlowEditor( {
	client,
	catalog,
	capabilities,
	id,
	openTest = false,
	assistant = null,
}: Props ) {
	const [ state, setState ] = useState< Loaded | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState< string | null >( null );
	const [ drafts, setDrafts ] = useState< ReadonlyMap< string, Draft > >(
		new Map()
	);
	const [ previewing, setPreviewing ] = useState( openTest );
	const [ marks, setMarks ] = useState< PreviewMarks | null >( null );
	const showResult = useCallback(
		( result: PreviewResult | null ) =>
			setMarks( result === null ? null : previewMarks( result ) ),
		[]
	);
	const [ generation, setGeneration ] = useState( 0 );
	// The conditions set aside while "every event" is chosen, for the flow as loaded; cleared
	// whenever the flow is read again.
	const keptConditions = useRef< JsonValue >( null );
	// The latest summary updater, for callbacks made before it is defined.
	const applySummaryRef = useRef<
		( summary: FlowSummary, issues?: ErrorDetail[], saved?: string ) => void
	>( () => undefined );
	// The tab shown first when the tabs are drawn again, such as the one holding the first
	// problem after publishing was refused.
	const [ openTab, setOpenTab ] = useState< TabName >( 'trigger' );
	const [ dialog, setDialog ] = useState< Dialog | null >( null );
	// The draft was discarded on the server but the live version is not shown yet: the screen
	// holds edits that no longer exist, so nothing can be saved or published until it is read.
	const [ stale, setStale ] = useState( false );

	useEffect( () => {
		let current = true;
		getFlow( client, id ).then(
			( flow ) => {
				if ( current ) {
					setState( load( flow, catalog ) );
					setDrafts( new Map() );
					keptConditions.current = null;
					setGeneration( ( value ) => value + 1 );
				}
			},
			( failure ) => {
				if ( current ) {
					setError( failureMessage( failure ) );
				}
			}
		);

		return () => {
			current = false;
		};
	}, [ client, catalog, id ] );

	const text = useMemo(
		() =>
			state?.root === null || state === null
				? ''
				: stringifyJson( state.root ),
		[ state ]
	);
	const dirty =
		state !== null &&
		( text !== state.saved || state.name !== state.flow.name );
	// A payload field's drawer previews that field alone on the trigger's first made-up sample.
	// A preview never sends.
	const editedRoot = state?.root ?? null;
	const samplePreview = useMemo< SamplePreview >( () => {
		if ( editedRoot === null ) {
			return null;
		}
		const trigger = textAt( editedRoot, '/trigger/id' );
		const sample = Object.keys( catalog.samples[ trigger ] ?? {} )[ 0 ];
		if ( sample === undefined ) {
			return null;
		}

		return ( payload ) =>
			preview(
				client,
				{
					definition: stringifyJson(
						payloadPreviewDefinition( editedRoot ).with(
							'payload',
							payload
						)
					),
				},
				{ kind: 'synthetic', id: sample, label: '' }
			);
	}, [ client, catalog, editedRoot ] );
	const invalidTabs = useMemo(
		() =>
			new Set(
				invalidKeys( drafts ).map(
					( key ) => key.split( '/' )[ 0 ] as TabName
				)
			),
		[ drafts ]
	);
	const blocked = invalidTabs.size > 0;
	// Every field text, accepted or not: a preview result no longer describes the screen
	// once one changes.
	const draftSignature = useMemo(
		() =>
			JSON.stringify(
				Array.from( drafts, ( [ key, draft ] ) => [ key, draft.text ] )
			),
		[ drafts ]
	);
	// Text that is not accepted is an unsaved change too: it is on screen but in no definition.
	const unsaved = dirty || blocked;
	const guard = useLeaveGuard( unsaved );
	const lockVersion = state?.flow.lockVersion ?? null;
	// Applying AI formatting saves the draft at once, at the proposal's lock version (D102).
	// Ask AI is only offered without unsaved changes, so the saved draft is what is on screen.
	const savedRoot = state?.root ?? null;
	const applyField = useCallback(
		async ( index: number, value: JsonObject, lock: number ) => {
			const payload =
				savedRoot === null ? undefined : savedRoot.get( 'payload' );
			const entries =
				payload instanceof JsonObject ? payload.get( 'entries' ) : null;
			const entry = Array.isArray( entries ) ? entries[ index ] : null;
			if (
				savedRoot === null ||
				! ( payload instanceof JsonObject ) ||
				! Array.isArray( entries ) ||
				! ( entry instanceof JsonObject )
			) {
				throw new ApiError( 'webhook_craft_ai_target_invalid', 400 );
			}
			const next = savedRoot.with(
				'payload',
				payload.with(
					'entries',
					entries.map( ( other, at ) =>
						at === index ? entry.with( 'value', value ) : other
					)
				)
			);
			const definition = stringifyJson( next );
			const result = await saveFlow( client, id, lock, { definition } );
			setState( ( previous ) =>
				previous === null ? previous : { ...previous, root: next }
			);
			applySummaryRef.current( result, result.issues, definition );
			setNotice(
				__(
					'Draft saved with the formatting from the AI assistant.',
					'webhook-craft'
				)
			);
		},
		[ client, id, savedRoot ]
	);
	const fieldAssistant = useMemo< FieldAssistant | null >(
		() =>
			assistant === null || lockVersion === null || stale
				? null
				: {
						client,
						flowId: id,
						lockVersion,
						unsaved,
						providers: assistant.providers,
						applyField,
					},
		[ assistant, applyField, client, id, lockVersion, stale, unsaved ]
	);

	useEffect( () => {
		if ( ! unsaved ) {
			return undefined;
		}

		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ unsaved ] );

	const draftsApi = useMemo< Drafts >(
		() => ( {
			get: ( key ) => drafts.get( key ),
			set: ( key, draft ) =>
				setDrafts( ( previous ) => withDraft( previous, key, draft ) ),
			clear: ( prefix ) =>
				setDrafts( ( previous ) => withoutDrafts( previous, prefix ) ),
			remap: ( prefix, to ) =>
				setDrafts( ( previous ) =>
					remapDrafts( previous, prefix, to )
				),
			invalidUnder: ( prefix ) =>
				invalidKeys( drafts ).some(
					( key ) => key === prefix || key.startsWith( prefix + '/' )
				),
		} ),
		[ drafts ]
	);

	const update = useCallback( ( root: JsonObject ) => {
		setState( ( previous ) =>
			previous === null ? previous : { ...previous, root }
		);
	}, [] );

	/**
	 * Sets one top-level part from its JSON text field; null is a value like any other.
	 */
	const setPart = useCallback( ( tab: TabName, value: JsonValue ) => {
		setState( ( previous ) =>
			previous === null || previous.root === null
				? previous
				: { ...previous, root: previous.root.with( tab, value ) }
		);
	}, [] );

	const applySummary = (
		summary: FlowSummary,
		issues?: ErrorDetail[],
		saved?: string,
		draftPublished?: boolean
	) => {
		setState( ( previous ) =>
			previous === null
				? previous
				: {
						...previous,
						flow: {
							...previous.flow,
							...summary,
							issues: issues ?? previous.flow.issues,
							draftPublished:
								draftPublished ??
								( saved === undefined
									? previous.flow.draftPublished
									: false ),
							definitionSource:
								saved === undefined
									? previous.flow.definitionSource
									: 'draft',
						},
						// The typed name stays: a later edit, or a rename not yet saved, is kept.
						saved: saved ?? previous.saved,
					}
		);
	};
	applySummaryRef.current = applySummary;

	const run = async ( label: string, action: () => Promise< void > ) => {
		setBusy( label );
		setError( null );
		setNotice( null );
		try {
			await action();
		} catch ( failure ) {
			setError( failureMessage( failure ) );
			if (
				failure instanceof ApiError &&
				failure.code === 'webhook_craft_definition_invalid'
			) {
				setState( ( previous ) =>
					previous === null
						? previous
						: {
								...previous,
								flow: {
									...previous.flow,
									issues: failure.details,
								},
							}
				);
				const first = failure.details
					.map( ( detail ) => tabOf( detail.pointer ) )
					.find( ( tab ) => tab !== null );
				if ( first !== undefined && first !== null ) {
					setOpenTab( first );
					setGeneration( ( value ) => value + 1 );
				}
			}
		}
		setBusy( null );
	};

	if ( state === null ) {
		return error === null ? (
			<Spinner />
		) : (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	}

	const { flow, root } = state;
	const grouped = issuesByTab( flow.issues );
	const scope = rootScope(
		catalog,
		root === null ? '' : textAt( root, '/trigger/id' )
	);

	const save = () =>
		run( 'save', async () => {
			if ( root === null ) {
				return;
			}
			const change: { name?: string; definition?: string } = {};
			if ( state.name !== flow.name ) {
				change.name = state.name;
			}
			if ( text !== state.saved || ! flow.hasDraft ) {
				change.definition = text;
			}
			const result = await saveFlow(
				client,
				flow.id,
				flow.lockVersion,
				change
			);
			applySummary(
				result,
				change.definition === undefined ? undefined : result.issues,
				change.definition === undefined ? undefined : text
			);
			setNotice( __( 'Draft saved.', 'webhook-craft' ) );
		} );

	const publish = () =>
		run( 'publish', async () => {
			applySummary(
				await flowAction(
					client,
					flow.id,
					flow.lockVersion,
					'publish'
				),
				undefined,
				undefined,
				true
			);
			setNotice(
				flow.enabled
					? __(
							'Published. The flow sends with the new version from now on.',
							'webhook-craft'
						)
					: __(
							'Published. Enable the flow when you want it to start sending.',
							'webhook-craft'
						)
			);
		} );

	const toggle = () =>
		run( 'toggle', async () => {
			applySummary(
				await flowAction(
					client,
					flow.id,
					flow.lockVersion,
					flow.enabled ? 'disable' : 'enable'
				)
			);
			setNotice(
				flow.enabled
					? __(
							'Disabled. The flow no longer sends; waiting deliveries are cancelled.',
							'webhook-craft'
						)
					: __(
							'Enabled. The flow sends for new events from now on.',
							'webhook-craft'
						)
			);
		} );

	/**
	 * Reads the flow again and shows it as saved; edits on screen are dropped.
	 */
	const reloadFlow = async () => {
		const fresh = await getFlow( client, flow.id );
		setState( load( fresh, catalog ) );
		setDrafts( new Map() );
		keptConditions.current = null;
		setMarks( null );
		setGeneration( ( value ) => value + 1 );
		setStale( false );
	};

	const reload = () => run( 'reload', reloadFlow );

	const discard = () =>
		run( 'discard', async () => {
			setDialog( null );
			if ( flow.hasDraft ) {
				// The discard is done once this answers: keep its lock version and state even if
				// reading the live version fails, and only read again until that works.
				applySummary(
					await flowAction(
						client,
						flow.id,
						flow.lockVersion,
						'discard'
					)
				);
				setStale( true );
			}
			await reloadFlow();
			setNotice(
				__(
					'Edits discarded. The draft is the live version again.',
					'webhook-craft'
				)
			);
		} );

	const published = flow.activeRevision !== null;
	const canPublish =
		! stale &&
		flow.hasDraft &&
		! flow.draftPublished &&
		! unsaved &&
		flow.issues.length === 0;
	// Edits that are not live yet: a saved draft that differs from the live version, or
	// changes on screen.
	const edited =
		published && ( unsaved || ( flow.hasDraft && ! flow.draftPublished ) );
	const summaries = root === null ? null : sectionSummaries( root, catalog );
	const menu = [
		...( published && edited
			? [
					{
						title: __( 'Review edits', 'webhook-craft' ),
						onClick: () => setDialog( { kind: 'review' } ),
					},
				]
			: [] ),
		...( published
			? [
					{
						title: __( 'View live version', 'webhook-craft' ),
						onClick: () =>
							setDialog( {
								kind: 'revision',
								id: flow.activeRevision?.id ?? 0,
							} ),
					},
					{
						title: sprintf(
							/* translators: %d: number of revisions. */
							__( 'Revisions (%d)', 'webhook-craft' ),
							flow.activeRevision?.revisionNo ?? 0
						),
						onClick: () => setDialog( { kind: 'revisions' } ),
					},
				]
			: [] ),
		...( capabilities.viewLogs && published
			? [
					{
						title: __( 'Deliveries of this flow', 'webhook-craft' ),
						onClick: () =>
							navigate( { view: 'deliveries', flow: flow.id } ),
					},
				]
			: [] ),
		...( published && edited
			? [
					{
						title: __( 'Discard edits…', 'webhook-craft' ),
						onClick: () => setDialog( { kind: 'discard' } ),
						isDestructive: true,
						className: 'webhook-craft-menu-destructive',
					},
				]
			: [] ),
	];

	let chip: { label: string; name: string; className: string } = {
		label: __( 'Draft', 'webhook-craft' ),
		name: __( 'Status: Draft', 'webhook-craft' ),
		className: 'is-draft',
	};
	if ( published ) {
		chip = edited
			? {
					label: __( 'Live · edited', 'webhook-craft' ),
					name: __( 'Status: Live · edited', 'webhook-craft' ),
					className: 'is-edited',
				}
			: {
					label: __( 'Live', 'webhook-craft' ),
					name: __( 'Status: Live', 'webhook-craft' ),
					className: 'is-live',
				};
	}

	const statusDetail = (): string[] => {
		if ( ! published ) {
			return [
				__(
					'Never published. Nothing is sent until you publish and turn sending on.',
					'webhook-craft'
				),
			];
		}
		const live = sprintf(
			/* translators: 1: revision number, 2: date and time. */
			__( 'Live: revision %1$d, published %2$s.', 'webhook-craft' ),
			flow.activeRevision?.revisionNo ?? 0,
			timeLabel( flow.activeRevision?.createdAt ?? null )
		);
		if ( unsaved ) {
			return [
				live,
				__(
					'You have unsaved changes; save, then publish them.',
					'webhook-craft'
				),
			];
		}
		return [
			live,
			edited
				? __(
						'The saved draft has edits that are not live yet.',
						'webhook-craft'
					)
				: __( 'The draft matches the live version.', 'webhook-craft' ),
		];
	};

	return (
		<div
			className={ `webhook-craft-editor${ previewing ? ' is-previewing' : '' }` }
		>
			<h1 className="screen-reader-text">
				{ sprintf(
					/* translators: %s: flow name. */
					__( 'Edit flow: %s', 'webhook-craft' ),
					flow.name
				) }
			</h1>
			<div className="webhook-craft-editor-bar">
				<Button
					variant="tertiary"
					className="webhook-craft-back"
					onClick={ () => navigate( { view: 'flows' } ) }
				>
					{ __( '← All flows', 'webhook-craft' ) }
				</Button>
				<div className="webhook-craft-editor-title">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						hideLabelFromVision
						label={ __( 'Flow name', 'webhook-craft' ) }
						value={ state.name }
						maxLength={ 191 }
						onChange={ ( name: string ) =>
							setState( ( previous ) =>
								previous === null
									? previous
									: { ...previous, name }
							)
						}
					/>
					<Dropdown
						className="webhook-craft-chip-dropdown"
						popoverProps={ { placement: 'bottom-start' } }
						renderToggle={ ( { isOpen, onToggle } ) => (
							<Button
								className={ `webhook-craft-chip ${ chip.className }` }
								aria-label={ chip.name }
								aria-expanded={ isOpen }
								onClick={ onToggle }
							>
								{ chip.label }
							</Button>
						) }
						renderContent={ ( { onClose } ) => (
							<div className="webhook-craft-chip-card">
								{ statusDetail().map( ( line ) => (
									<p key={ line }>{ line }</p>
								) ) }
								{ menu.length > 0 && (
									<ul>
										{ menu.map( ( item ) => (
											<li key={ item.title }>
												<Button
													variant="link"
													isDestructive={
														'isDestructive' in item
													}
													onClick={ () => {
														onClose();
														item.onClick();
													} }
												>
													{ item.title }
												</Button>
											</li>
										) ) }
									</ul>
								) }
							</div>
						) }
					/>
					{ unsaved && (
						<span className="webhook-craft-muted">
							{ __( 'Unsaved changes', 'webhook-craft' ) }
						</span>
					) }
				</div>
				<div className="webhook-craft-editor-actions">
					<span className="webhook-craft-sending">
						<button
							type="button"
							role="switch"
							className="webhook-craft-switch"
							aria-checked={ flow.enabled }
							aria-label={ __( 'Sending', 'webhook-craft' ) }
							disabled={ busy !== null || stale || ! published }
							onClick={ toggle }
						/>
						<span aria-hidden="true">
							{ __( 'Sending', 'webhook-craft' ) }
						</span>
					</span>
					<Button
						variant="tertiary"
						isPressed={ previewing }
						aria-expanded={ previewing }
						onClick={ () => setPreviewing( ! previewing ) }
					>
						{ __( 'Preview', 'webhook-craft' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ save }
						isBusy={ busy === 'save' }
						disabled={
							busy !== null ||
							stale ||
							root === null ||
							blocked ||
							( ! dirty && flow.hasDraft )
						}
					>
						{ __( 'Save draft', 'webhook-craft' ) }
					</Button>
					<span className="webhook-craft-split">
						<Button
							variant="primary"
							onClick={
								published
									? () => setDialog( { kind: 'review' } )
									: publish
							}
							isBusy={ busy === 'publish' }
							disabled={ busy !== null || stale || ! canPublish }
						>
							{ published
								? __( 'Publish changes', 'webhook-craft' )
								: __( 'Publish', 'webhook-craft' ) }
						</Button>
						{ menu.length > 0 && (
							<DropdownMenu
								icon={ chevronDown }
								label={ __( 'More actions', 'webhook-craft' ) }
								toggleProps={ {
									variant: 'primary',
									disabled: busy !== null || stale,
								} }
								controls={ menu }
							/>
						) }
					</span>
				</div>
			</div>
			{ ! published && (
				<p className="description">
					{ __(
						'Saving and preview never send anything. Publishing creates a new revision without turning sending on.',
						'webhook-craft'
					) }
				</p>
			) }
			{ error !== null && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ stale && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ __(
							'The edits were discarded, but the live version could not be loaded. Reload it before making changes.',
							'webhook-craft'
						) }
					</p>
					<Button
						variant="secondary"
						onClick={ reload }
						isBusy={ busy === 'reload' }
						disabled={ busy !== null }
					>
						{ __( 'Reload', 'webhook-craft' ) }
					</Button>
				</Notice>
			) }
			{ notice !== null && (
				<Notice status="success" onRemove={ () => setNotice( null ) }>
					{ notice }
				</Notice>
			) }
			{ blocked && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Fix the fields marked with ! before saving or publishing.',
						'webhook-craft'
					) }
				</Notice>
			) }
			<IssueList issues={ grouped.general } />
			<div className="webhook-craft-editor-body">
				{ root !== null && summaries !== null && (
					<div
						className="webhook-craft-sections"
						role="tablist"
						aria-orientation="vertical"
						aria-label={ __( 'Flow sections', 'webhook-craft' ) }
					>
						{ TABS.map( ( name ) => (
							<button
								key={ name }
								type="button"
								role="tab"
								id={ `webhook-craft-section-${ name }` }
								aria-controls="webhook-craft-section-panel"
								aria-selected={ openTab === name }
								aria-labelledby={ `webhook-craft-section-${ name }-title webhook-craft-section-${ name }-summary` }
								tabIndex={ openTab === name ? 0 : -1 }
								className={ `webhook-craft-section${
									openTab === name ? ' is-active' : ''
								}${
									grouped[ name ].length > 0 ||
									invalidTabs.has( name )
										? ' has-issues'
										: ''
								}` }
								onClick={ () => setOpenTab( name ) }
								onKeyDown={ ( event ) => {
									const step =
										{ ArrowDown: 1, ArrowUp: -1 }[
											event.key
										] ?? 0;
									if ( step === 0 ) {
										return;
									}
									event.preventDefault();
									const next =
										TABS[
											( TABS.indexOf( name ) +
												step +
												TABS.length ) %
												TABS.length
										] ?? name;
									setOpenTab( next );
									document
										.getElementById(
											`webhook-craft-section-${ next }`
										)
										?.focus();
								} }
							>
								<span
									id={ `webhook-craft-section-${ name }-title` }
									className="webhook-craft-section-title"
								>
									{ tabTitle(
										sectionTitle( name ),
										grouped[ name ].length,
										invalidTabs.has( name )
									) }
								</span>{ ' ' }
								<span
									id={ `webhook-craft-section-${ name }-summary` }
									className="webhook-craft-section-summary"
								>
									{ summaries[ name ] }
								</span>
							</button>
						) ) }
					</div>
				) }
				<div className="webhook-craft-editor-main">
					{ root === null ? (
						<Notice status="error" isDismissible={ false }>
							{ __(
								'This definition cannot be shown in the editor. It is kept unchanged; publishing and enabling still work.',
								'webhook-craft'
							) }
						</Notice>
					) : (
						<DraftsContext.Provider value={ draftsApi }>
							<PreviewMarksContext.Provider value={ marks }>
								<SamplePreviewContext.Provider
									value={ samplePreview }
								>
									<FieldAssistantContext.Provider
										value={ fieldAssistant }
									>
										<div
											key={ generation }
											id="webhook-craft-section-panel"
											role="tabpanel"
											aria-labelledby={ `webhook-craft-section-${ openTab }-title` }
											className="webhook-craft-tab"
										>
											<h2 className="webhook-craft-section-heading">
												{ sectionTitle( openTab ) }
											</h2>
											<IssueList
												issues={ grouped[ openTab ] }
											/>
											{ openTab === 'trigger' && (
												<TriggerTab
													root={ root }
													catalog={ catalog }
													onChange={ update }
													published={ published }
												/>
											) }
											{ openTab === 'conditions' && (
												<BuilderOrJson
													member="conditions"
													jsonLabel={ __(
														'Conditions (JSON)',
														'webhook-craft'
													) }
													jsonHelp={ __(
														'null sends for every event; a condition group limits which events send.',
														'webhook-craft'
													) }
													rows={ 16 }
													value={
														root.get(
															'conditions'
														) ?? null
													}
													onChange={ ( value ) =>
														setPart(
															'conditions',
															value
														)
													}
												>
													<ConditionsBuilder
														value={
															root.get(
																'conditions'
															) ?? null
														}
														catalog={ catalog }
														scope={ scope }
														remembered={
															keptConditions
														}
														onChange={ ( value ) =>
															setPart(
																'conditions',
																value
															)
														}
													/>
												</BuilderOrJson>
											) }
											{ openTab === 'payload' && (
												<BuilderOrJson
													member="payload"
													jsonLabel={ __(
														'Payload (JSON)',
														'webhook-craft'
													) }
													jsonHelp={ __(
														'The payload tree the flow builds. Use Preview to see the JSON it produces.',
														'webhook-craft'
													) }
													rows={ 24 }
													value={
														root.get( 'payload' ) ??
														null
													}
													onChange={ ( value ) =>
														setPart(
															'payload',
															value
														)
													}
												>
													<PayloadBuilder
														value={
															root.get(
																'payload'
															) ?? null
														}
														catalog={ catalog }
														scope={ scope }
														onChange={ ( value ) =>
															setPart(
																'payload',
																value
															)
														}
													/>
												</BuilderOrJson>
											) }
											{ openTab === 'destination' && (
												<DestinationTab
													root={ root }
													catalog={ catalog }
													client={ client }
													canListCredentials={
														capabilities.manageCredentials
													}
													scope={ scope }
													onChange={ update }
												/>
											) }
											{ openTab === 'delivery' && (
												<DeliveryTab
													root={ root }
													catalog={ catalog }
													onChange={ update }
												/>
											) }
										</div>
									</FieldAssistantContext.Provider>
								</SamplePreviewContext.Provider>
							</PreviewMarksContext.Provider>
						</DraftsContext.Provider>
					) }
				</div>
				{ guard.pending !== null && (
					<Modal
						className="webhook-craft-modal"
						title={ __(
							'Leave with unsaved changes?',
							'webhook-craft'
						) }
						onRequestClose={ guard.stay }
					>
						<p>
							{ __(
								'This flow has changes that are not saved. Leaving discards them.',
								'webhook-craft'
							) }
						</p>
						<div className="webhook-craft-modal-actions">
							<Button variant="primary" onClick={ guard.stay }>
								{ __( 'Stay', 'webhook-craft' ) }
							</Button>
							<Button
								variant="secondary"
								isDestructive
								onClick={ guard.leave }
							>
								{ __( 'Discard changes', 'webhook-craft' ) }
							</Button>
						</div>
					</Modal>
				) }
				{ previewing && (
					<PreviewPanel
						client={ client }
						flow={ flow }
						triggerId={
							root === null
								? ( flow.activeRevision?.triggerId ?? '' )
								: textOf( root )
						}
						unsaved={ dirty && root !== null ? text : null }
						blocked={ blocked }
						edits={ draftSignature }
						canSendTests={
							capabilities.sendTests && capabilities.manageFlows
						}
						canViewLogs={ capabilities.viewLogs }
						onResult={ showResult }
						onClose={ () => setPreviewing( false ) }
					/>
				) }
			</div>
			{ dialog?.kind === 'review' &&
				flow.activeRevision !== null &&
				root !== null && (
					<ReviewEdits
						client={ client }
						catalog={ catalog }
						flow={ flow.id }
						live={ flow.activeRevision.id }
						draft={ root }
						enabled={ flow.enabled }
						canPublish={ canPublish }
						busy={ busy === 'publish' }
						onPublish={ () => {
							setDialog( null );
							publish();
						} }
						onClose={ () => setDialog( null ) }
					/>
				) }
			{ dialog?.kind === 'revision' && (
				<RevisionView
					client={ client }
					catalog={ catalog }
					flow={ flow.id }
					revision={ dialog.id }
					onClose={ () => setDialog( null ) }
				/>
			) }
			{ dialog?.kind === 'revisions' && (
				<RevisionsPanel
					client={ client }
					flow={ flow.id }
					onView={ ( revisionId ) =>
						setDialog( { kind: 'revision', id: revisionId } )
					}
					onClose={ () => setDialog( null ) }
				/>
			) }
			{ dialog?.kind === 'discard' && (
				<DiscardConfirm
					busy={ busy === 'discard' }
					onDiscard={ discard }
					onClose={ () => setDialog( null ) }
				/>
			) }
		</div>
	);
}

function textOf( root: JsonObject ): string {
	const trigger = root.get( 'trigger' );
	const id = trigger instanceof JsonObject ? trigger.get( 'id' ) : undefined;
	return typeof id === 'string' ? id : '';
}

function tabTitle( title: string, issues: number, invalid: boolean ): string {
	const named = invalid
		? sprintf(
				/* translators: %s: tab name, marked as holding text that is not accepted. */
				__( '%s !', 'webhook-craft' ),
				title
			)
		: title;
	return issues === 0
		? named
		: sprintf(
				/* translators: 1: tab name, 2: number of issues. */
				__( '%1$s (%2$d)', 'webhook-craft' ),
				named,
				issues
			);
}
