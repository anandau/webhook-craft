/**
 * The add-flow wizard: one step at a time, from the trigger to the review, then one request
 * creates the flow with its draft. Publishing and turning sending on happen only when the
 * administrator asks for it on the review step. Later changes are made in the editor.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	CheckboxControl,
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
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client, ErrorDetail } from '../api/client';
import { createFlow, flowAction, getFlow, preview } from '../api/flows';
import type { Catalog, FlowSummary, PreviewResult } from '../api/flows';
import type { Capabilities } from '../boot';
import { IssueList } from '../components/IssueList';
import { ConditionsBuilder } from '../editor/builders';
import {
	DraftsContext,
	invalidKeys,
	remapDrafts,
	withDraft,
	withoutDrafts,
} from '../editor/drafts';
import type { Draft, Drafts } from '../editor/drafts';
import { starterDefinition, text as textAt } from '../editor/model';
import { rootScope } from '../editor/scope';
import { sectionSummaries, sectionTitle } from '../editor/sections';
import {
	DeliveryTab,
	DestinationTab,
	TriggerList,
	TriggerTab,
} from '../editor/tabs';
import {
	WIZARD_STEPS,
	defaultSelection,
	offeredFields,
	missingFields,
	payloadKeys,
	payloadOf,
	payloadPreviewDefinition,
} from '../editor/wizard';
import type { WizardStep } from '../editor/wizard';
import { JsonObject, formatJsonText, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { failureMessage } from '../messages';
import { navigate, useLeaveGuard } from '../router';

interface Props {
	client: Client;
	catalog: Catalog;
	capabilities: Capabilities;
	/** A trigger to start with, from a starter example. */
	trigger?: string | undefined;
}

/**
 * What creating ended with. After a failed publish or enable, the state is the one read back
 * from the server, or unknown when it could not be read: a write whose answer was lost may
 * still have been applied.
 */
type Outcome =
	| { kind: 'draft' }
	| { kind: 'on' }
	| { kind: 'issues'; issues: ErrorDetail[] }
	| { kind: 'unpublished'; message: string }
	| { kind: 'published'; message: string }
	| { kind: 'unknown'; message: string };

interface Done {
	flow: FlowSummary;
	outcome: Outcome;
}

function stepTitle( step: WizardStep ): string {
	return step === 'review'
		? __( 'Review', 'webhook-craft' )
		: sectionTitle( step );
}

/**
 * A definition for a trigger: the starting definition with the trigger set and its usual
 * fields as the payload.
 *
 * @param catalog Catalog.
 * @param trigger Trigger ID, or an empty string.
 */
function startFor( catalog: Catalog, trigger: string ): JsonObject {
	const root = starterDefinition( catalog );
	if ( trigger === '' ) {
		return root;
	}
	const fields = offeredFields( catalog, trigger );

	return root
		.with(
			'trigger',
			new JsonObject( [
				[ 'id', trigger ],
				[ 'options', new JsonObject() ],
			] )
		)
		.with( 'payload', payloadOf( fields, defaultSelection( fields ) ) );
}

export function AddFlow( { client, catalog, capabilities, trigger }: Props ) {
	const first =
		trigger !== undefined &&
		catalog.triggers.some( ( entry ) => entry.id === trigger )
			? trigger
			: '';
	// The definition as edited; its payload is made from the fields ticked.
	const [ base, setBase ] = useState( () => startFor( catalog, first ) );
	// Whether the administrator changed anything, so leaving asks first.
	const [ touched, setTouched ] = useState( false );
	const [ selected, setSelected ] = useState< string[] >( () =>
		defaultSelection( offeredFields( catalog, first ) )
	);
	const [ step, setStep ] = useState< WizardStep >( 'trigger' );
	// The furthest step reached: the steps bar opens any step up to it.
	const [ reached, setReached ] = useState( 0 );
	const [ name, setName ] = useState( '' );
	const [ turnOn, setTurnOn ] = useState( false );
	const [ drafts, setDrafts ] = useState< ReadonlyMap< string, Draft > >(
		new Map()
	);
	const kept = useRef< JsonValue >( null );
	// Fields the administrator ticked or unticked for the current trigger: the sample check
	// leaves their choice alone.
	const edited = useRef< Set< string > >( new Set() );
	const [ busy, setBusy ] = useState< 'create' | 'exit' | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ done, setDone ] = useState< Done | null >( null );
	const heading = useRef< HTMLHeadingElement >( null );
	// Fields the trigger's sample has no value for, such as a status the trigger does not set.
	const [ missing, setMissing ] = useState< {
		trigger: string;
		refs: string[];
	} | null >( null );

	const triggerId = textAt( base, '/trigger/id' );
	const triggerInfo = catalog.triggers.find(
		( entry ) => entry.id === triggerId
	);
	const fields = useMemo(
		() => offeredFields( catalog, triggerId ),
		[ catalog, triggerId ]
	);
	const scope = useMemo(
		() => rootScope( catalog, triggerId ),
		[ catalog, triggerId ]
	);
	const root = useMemo(
		() =>
			triggerId === ''
				? base
				: base.with( 'payload', payloadOf( fields, selected ) ),
		[ base, fields, selected, triggerId ]
	);
	const setRoot = useCallback( ( next: JsonObject ) => {
		setTouched( true );
		setBase( next );
	}, [] );
	const definitionText = useMemo( () => stringifyJson( root ), [ root ] );
	const invalid = useMemo(
		() =>
			new Set(
				invalidKeys( drafts ).map( ( key ) => key.split( '/' )[ 0 ] )
			),
		[ drafts ]
	);
	const started = touched || name !== '';
	const guard = useLeaveGuard( started && done === null && busy === null );

	useEffect( () => {
		if ( ! started || done !== null ) {
			return undefined;
		}
		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ started, done ] );

	useEffect( () => {
		const sample = Object.keys( catalog.samples[ triggerId ] ?? {} )[ 0 ];
		if ( triggerId === '' || sample === undefined ) {
			return undefined;
		}
		let current = true;
		const offered = offeredFields( catalog, triggerId );
		const probe = payloadPreviewDefinition(
			startFor( catalog, triggerId ).with(
				'payload',
				payloadOf(
					offered,
					offered.map( ( field ) => field.ref ),
					true
				)
			)
		);
		preview(
			client,
			{ definition: stringifyJson( probe ) },
			{ kind: 'synthetic', id: sample, label: '' }
		).then(
			( result ) => {
				if ( ! current || result.payloadJson === null ) {
					return;
				}
				const refs = missingFields( offered, result.payloadJson );
				setMissing( { trigger: triggerId, refs } );
				setSelected( ( previous ) =>
					previous.filter(
						( ref ) =>
							! refs.includes( ref ) || edited.current.has( ref )
					)
				);
			},
			() => undefined
		);

		return () => {
			current = false;
		};
	}, [ client, catalog, triggerId ] );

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

	/**
	 * Takes an edited definition. A new trigger starts the conditions and payload again:
	 * the old trigger's fields may not exist for it.
	 */
	const update = useCallback(
		( next: JsonObject ) => {
			const nextTrigger = textAt( next, '/trigger/id' );
			if ( nextTrigger === textAt( root, '/trigger/id' ) ) {
				setRoot( next );
				return;
			}
			const offered = offeredFields( catalog, nextTrigger );
			const chosen = defaultSelection( offered );
			kept.current = null;
			edited.current = new Set();
			setTouched( true );
			setMissing( null );
			setDrafts( ( previous ) =>
				withoutDrafts(
					withoutDrafts( previous, 'conditions' ),
					'payload'
				)
			);
			setSelected( chosen );
			setBase( next.with( 'conditions', null ) );
		},
		[ catalog, root, setRoot ]
	);

	const choose = ( ref: string, on: boolean ) => {
		const next = on
			? [ ...selected, ref ]
			: selected.filter( ( entry ) => entry !== ref );
		edited.current.add( ref );
		setTouched( true );
		setSelected( next );
	};

	const index = WIZARD_STEPS.indexOf( step );
	const show = ( next: WizardStep ) => {
		setStep( next );
		setReached( ( value ) =>
			Math.max( value, WIZARD_STEPS.indexOf( next ) )
		);
		setError( null );
	};

	useEffect( () => {
		heading.current?.focus();
	}, [ step, done ] );

	const summaries = sectionSummaries( root, catalog );
	const blocker = ( (): string | null => {
		if ( step === 'trigger' && triggerInfo === undefined ) {
			return __( 'Choose a trigger to continue.', 'webhook-craft' );
		}
		if ( step !== 'review' && invalid.has( step ) ) {
			return __(
				'Fix the highlighted values to continue.',
				'webhook-craft'
			);
		}
		if (
			step === 'destination' &&
			textAt( root, '/destination/url' ).trim() === ''
		) {
			return __(
				'Enter the destination URL to continue.',
				'webhook-craft'
			);
		}
		return null;
	} )();
	const finalName =
		name.trim() !== ''
			? name.trim()
			: ( triggerInfo?.label ?? __( 'New flow', 'webhook-craft' ) );

	const create = async ( exit: boolean ) => {
		setBusy( exit ? 'exit' : 'create' );
		setError( null );
		let created: FlowSummary & { issues: ErrorDetail[] };
		try {
			created = await createFlow( client, finalName, definitionText );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
			setBusy( null );
			return;
		}

		if ( exit ) {
			navigate( { view: 'flow', id: created.id }, { force: true } );
			return;
		}

		let outcome: Outcome = { kind: 'draft' };
		if ( turnOn && created.issues.length > 0 ) {
			outcome = { kind: 'issues', issues: created.issues };
		} else if ( turnOn ) {
			try {
				const published = await flowAction(
					client,
					created.id,
					created.lockVersion,
					'publish'
				);
				await flowAction(
					client,
					created.id,
					published.lockVersion,
					'enable'
				);
				outcome = { kind: 'on' };
			} catch ( failure ) {
				outcome = await confirmedOutcome(
					client,
					created.id,
					failureMessage( failure )
				);
			}
		}
		setBusy( null );
		setDone( { flow: created, outcome } );
	};

	if ( done !== null ) {
		return (
			<FlowCreated
				done={ done }
				canTest={ capabilities.sendTests }
				heading={ heading }
			/>
		);
	}

	return (
		<div className="webhook-craft-wizard">
			<div className="webhook-craft-wizard-header">
				<Button
					variant="link"
					onClick={ () => navigate( { view: 'flows' } ) }
				>
					{ __( '← All flows', 'webhook-craft' ) }
				</Button>
				<h1>{ __( 'Add flow', 'webhook-craft' ) }</h1>
				<Button
					variant="tertiary"
					disabled={ busy !== null || invalid.size > 0 }
					isBusy={ busy === 'exit' }
					onClick={ () => void create( true ) }
				>
					{ __( 'Save as draft and exit', 'webhook-craft' ) }
				</Button>
			</div>
			<nav aria-label={ __( 'Steps', 'webhook-craft' ) }>
				<ol className="webhook-craft-wizard-steps">
					{ WIZARD_STEPS.map( ( entry, position ) => {
						const finished = position < reached && entry !== step;
						return (
							<li key={ entry }>
								<button
									type="button"
									className="webhook-craft-wizard-step"
									aria-current={
										entry === step ? 'step' : undefined
									}
									disabled={
										position > reached ||
										( position > index && blocker !== null )
									}
									onClick={ () => show( entry ) }
								>
									<span
										className="webhook-craft-wizard-mark"
										aria-hidden="true"
									>
										{ finished ? '✓' : position + 1 }
									</span>
									<span className="webhook-craft-wizard-step-text">
										<strong>{ stepTitle( entry ) }</strong>
										{ finished && entry !== 'review' && (
											<span className="webhook-craft-muted">
												{ summaries[ entry ] }
											</span>
										) }
									</span>
								</button>
							</li>
						);
					} ) }
				</ol>
			</nav>
			<DraftsContext.Provider value={ draftsApi }>
				<section className="webhook-craft-wizard-body">
					<h2 ref={ heading } tabIndex={ -1 }>
						{ stepHeading( step ) }
					</h2>
					<p className="webhook-craft-muted">{ stepIntro( step ) }</p>
					{ error !== null && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ step === 'trigger' &&
						( triggerInfo === undefined ? (
							<TriggerList
								catalog={ catalog }
								current={ triggerId }
								onChoose={ ( id ) =>
									update(
										root.with(
											'trigger',
											new JsonObject( [
												[ 'id', id ],
												[ 'options', new JsonObject() ],
											] )
										)
									)
								}
							/>
						) : (
							<TriggerTab
								root={ root }
								catalog={ catalog }
								onChange={ update }
								announceChange={ false }
							/>
						) ) }
					{ step === 'conditions' && (
						<ConditionsBuilder
							value={ root.get( 'conditions' ) ?? null }
							catalog={ catalog }
							scope={ scope }
							remembered={ kept }
							onChange={ ( value ) =>
								setRoot( root.with( 'conditions', value ) )
							}
						/>
					) }
					{ step === 'payload' && (
						<PayloadStep
							client={ client }
							catalog={ catalog }
							root={ root }
							fields={ fields }
							selected={ selected }
							missing={
								missing?.trigger === triggerId
									? missing.refs
									: []
							}
							onChoose={ choose }
						/>
					) }
					{ step === 'destination' && (
						<DestinationTab
							root={ root }
							catalog={ catalog }
							client={ client }
							canListCredentials={
								capabilities.manageCredentials
							}
							scope={ scope }
							onChange={ setRoot }
						/>
					) }
					{ step === 'delivery' && (
						<DeliveryTab
							root={ root }
							catalog={ catalog }
							onChange={ setRoot }
						/>
					) }
					{ step === 'review' && (
						<Review
							summaries={ summaries }
							name={ name }
							placeholder={ finalName }
							turnOn={ turnOn }
							onName={ setName }
							onTurnOn={ setTurnOn }
							onChange={ show }
						/>
					) }
				</section>
			</DraftsContext.Provider>
			<div className="webhook-craft-wizard-footer">
				{ index > 0 && (
					<Button
						variant="secondary"
						disabled={ busy !== null }
						onClick={ () =>
							show( WIZARD_STEPS[ index - 1 ] ?? 'trigger' )
						}
					>
						{ __( 'Back', 'webhook-craft' ) }
					</Button>
				) }
				<span className="webhook-craft-wizard-blocker" role="status">
					{ blocker ?? '' }
				</span>
				{ step === 'conditions' && (
					<Button
						variant="tertiary"
						disabled={ busy !== null }
						onClick={ () => {
							setRoot( root.with( 'conditions', null ) );
							setDrafts( ( previous ) =>
								withoutDrafts( previous, 'conditions' )
							);
							show( 'payload' );
						} }
					>
						{ __( 'Skip', 'webhook-craft' ) }
					</Button>
				) }
				{ step === 'review' ? (
					<Button
						variant="primary"
						isBusy={ busy === 'create' }
						disabled={ busy !== null || invalid.size > 0 }
						onClick={ () => void create( false ) }
					>
						{ __( 'Create flow', 'webhook-craft' ) }
					</Button>
				) : (
					<Button
						variant="primary"
						disabled={ busy !== null || blocker !== null }
						onClick={ () =>
							show( WIZARD_STEPS[ index + 1 ] ?? 'review' )
						}
					>
						{ __( 'Next', 'webhook-craft' ) }
					</Button>
				) }
			</div>
			{ guard.pending !== null && (
				<Modal
					className="webhook-craft-modal"
					title={ __(
						'Leave without creating the flow?',
						'webhook-craft'
					) }
					onRequestClose={ guard.stay }
				>
					<p>
						{ __(
							'The flow is not created yet. Leaving discards what you chose.',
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
							{ __( 'Discard', 'webhook-craft' ) }
						</Button>
					</div>
				</Modal>
			) }
		</div>
	);
}

/**
 * The flow's state after publishing or enabling failed, read back from the server, since a
 * write whose answer was lost may have been applied.
 *
 * @param client  Client.
 * @param id      Flow.
 * @param message What failed, in words.
 */
async function confirmedOutcome(
	client: Client,
	id: number,
	message: string
): Promise< Outcome > {
	try {
		const flow = await getFlow( client, id );
		if ( flow.enabled ) {
			return { kind: 'on' };
		}
		return flow.activeRevision === null
			? { kind: 'unpublished', message }
			: { kind: 'published', message };
	} catch {
		return { kind: 'unknown', message };
	}
}

function stepHeading( step: WizardStep ): string {
	switch ( step ) {
		case 'trigger':
			return __( 'What should start this flow?', 'webhook-craft' );
		case 'conditions':
			return __( 'Send for every event, or only some?', 'webhook-craft' );
		case 'payload':
			return __( 'What data should be sent?', 'webhook-craft' );
		case 'destination':
			return __( 'Where should it be sent?', 'webhook-craft' );
		case 'delivery':
			return __( 'If a delivery fails', 'webhook-craft' );
		default:
			return __( 'Review and create', 'webhook-craft' );
	}
}

function stepIntro( step: WizardStep ): string {
	switch ( step ) {
		case 'trigger':
			return __(
				'Choose the event that starts the flow. You can change it later in the editor.',
				'webhook-craft'
			);
		case 'conditions':
			return __(
				'Optional. Most flows send every event.',
				'webhook-craft'
			);
		case 'payload':
			return __(
				'The usual fields are ticked; personal data is sent only if you tick it. Rename keys and add formatting later in the editor.',
				'webhook-craft'
			);
		case 'destination':
			return __(
				'Nothing is sent while you set this up.',
				'webhook-craft'
			);
		case 'delivery':
			return __(
				'The receiving app can be down or busy. Webhook Craft retries for you.',
				'webhook-craft'
			);
		default:
			return __(
				'Check each part, name the flow, and create it.',
				'webhook-craft'
			);
	}
}

/**
 * The payload step: the trigger's single values to tick, and the payload they make with
 * synthetic sample data.
 *
 * @param props          Props.
 * @param props.client   Client.
 * @param props.catalog  Catalog.
 * @param props.root     Definition.
 * @param props.fields   Offered fields.
 * @param props.selected Chosen field references.
 * @param props.missing  Fields the sample has no value for.
 * @param props.onChoose Ticks or unticks a field.
 */
function PayloadStep( {
	client,
	catalog,
	root,
	fields,
	selected,
	missing,
	onChoose,
}: {
	client: Client;
	catalog: Catalog;
	root: JsonObject;
	fields: ReturnType< typeof offeredFields >;
	selected: readonly string[];
	missing: readonly string[];
	onChoose: ( ref: string, on: boolean ) => void;
} ) {
	const trigger = textAt( root, '/trigger/id' );
	const sample = Object.keys( catalog.samples[ trigger ] ?? {} )[ 0 ];
	const previewText = useMemo(
		() => stringifyJson( payloadPreviewDefinition( root ) ),
		[ root ]
	);
	const [ result, setResult ] = useState< PreviewResult | null >( null );
	const [ failed, setFailed ] = useState< string | null >( null );
	const [ loading, setLoading ] = useState( false );

	useEffect( () => {
		if ( sample === undefined ) {
			return undefined;
		}
		let current = true;
		setLoading( true );
		const timer = window.setTimeout( () => {
			preview(
				client,
				{ definition: previewText },
				{ kind: 'synthetic', id: sample, label: '' }
			).then(
				( next ) => {
					if ( current ) {
						setResult( next );
						setFailed( null );
						setLoading( false );
					}
				},
				( failure ) => {
					if ( current ) {
						setFailed( failureMessage( failure ) );
						setLoading( false );
					}
				}
			);
		}, 400 );

		return () => {
			current = false;
			window.clearTimeout( timer );
		};
	}, [ client, previewText, sample ] );

	const keys = payloadKeys( fields );
	const groups = new Map< string, typeof fields >();
	for ( const field of fields ) {
		groups.set( field.group, [
			...( groups.get( field.group ) ?? [] ),
			field,
		] );
	}

	return (
		<div className="webhook-craft-wizard-payload">
			<div>
				{ fields.length === 0 && (
					<p className="webhook-craft-muted">
						{ __(
							'This trigger offers no single values. Build the payload in the editor.',
							'webhook-craft'
						) }
					</p>
				) }
				{ Array.from( groups ).map( ( [ group, entries ] ) => (
					<fieldset
						key={ group }
						className="webhook-craft-wizard-fields"
					>
						<legend>{ group }</legend>
						{ entries.map( ( field ) => (
							<div
								key={ field.ref }
								className="webhook-craft-wizard-field"
							>
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ field.label }
									checked={ selected.includes( field.ref ) }
									onChange={ ( on ) =>
										onChoose( field.ref, on )
									}
								/>
								<span className="webhook-craft-muted">
									{ __( 'sent as', 'webhook-craft' ) }{ ' ' }
									<code>{ keys.get( field.ref ) }</code>
								</span>
								{ field.sensitivity === 'personal' && (
									<span className="webhook-craft-badge">
										{ __(
											'Personal data',
											'webhook-craft'
										) }
									</span>
								) }
								{ missing.includes( field.ref ) && (
									<span className="webhook-craft-muted">
										{ __(
											'No value in the sample: this trigger may not set it.',
											'webhook-craft'
										) }
									</span>
								) }
							</div>
						) ) }
					</fieldset>
				) ) }
			</div>
			<div className="webhook-craft-wizard-preview">
				<h3>{ __( 'Preview with sample data', 'webhook-craft' ) }</h3>
				{ sample === undefined && (
					<p className="webhook-craft-muted">
						{ __(
							'There is no sample data for this trigger.',
							'webhook-craft'
						) }
					</p>
				) }
				{ loading && result === null && <Spinner /> }
				{ failed !== null && (
					<Notice status="error" isDismissible={ false }>
						{ failed }
					</Notice>
				) }
				{ result !== null && result.payloadJson !== null && (
					<pre
						className="webhook-craft-code"
						role="region"
						aria-label={ __( 'Payload preview', 'webhook-craft' ) }
						tabIndex={ 0 }
					>
						{ formatJsonText( result.payloadJson ) }
					</pre>
				) }
				{ result !== null && result.errors.length > 0 && (
					<IssueList issues={ result.errors } />
				) }
			</div>
		</div>
	);
}

/**
 * The review step: every part's summary with a link back to it, the name, and whether to
 * publish and turn sending on at once.
 *
 * @param props             Props.
 * @param props.summaries   Part summaries.
 * @param props.name        Name typed.
 * @param props.placeholder Name used when none is typed.
 * @param props.turnOn      Whether to turn sending on.
 * @param props.onName      Sets the name.
 * @param props.onTurnOn    Sets whether to turn sending on.
 * @param props.onChange    Opens a step.
 */
function Review( {
	summaries,
	name,
	placeholder,
	turnOn,
	onName,
	onTurnOn,
	onChange,
}: {
	summaries: ReturnType< typeof sectionSummaries >;
	name: string;
	placeholder: string;
	turnOn: boolean;
	onName: ( name: string ) => void;
	onTurnOn: ( on: boolean ) => void;
	onChange: ( step: WizardStep ) => void;
} ) {
	return (
		<div className="webhook-craft-wizard-review">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Flow name', 'webhook-craft' ) }
				help={ sprintf(
					/* translators: %s: the name used when none is typed. */
					__(
						'For you and other administrators; it is never sent. Left empty, the flow is named “%s”.',
						'webhook-craft'
					),
					placeholder
				) }
				value={ name }
				maxLength={ 191 }
				onChange={ onName }
			/>
			<dl className="webhook-craft-wizard-summary">
				{ WIZARD_STEPS.filter(
					( entry ): entry is Exclude< WizardStep, 'review' > =>
						entry !== 'review'
				).map( ( entry ) => (
					<div key={ entry }>
						<dt>{ sectionTitle( entry ) }</dt>
						<dd>{ summaries[ entry ] }</dd>
						<dd>
							<Button
								variant="link"
								onClick={ () => onChange( entry ) }
								aria-label={ sprintf(
									/* translators: %s: part of the flow, such as Trigger. */
									__( 'Change %s', 'webhook-craft' ),
									sectionTitle( entry )
								) }
							>
								{ __( 'Change', 'webhook-craft' ) }
							</Button>
						</dd>
					</div>
				) ) }
			</dl>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Turn on sending now', 'webhook-craft' ) }
				help={
					turnOn
						? __(
								'The flow is published and starts sending for new events as soon as it is created.',
								'webhook-craft'
							)
						: __(
								'The flow is created as a draft. Nothing is sent until you publish it and turn sending on; you can publish first and send a test before turning sending on.',
								'webhook-craft'
							)
				}
				checked={ turnOn }
				onChange={ onTurnOn }
			/>
		</div>
	);
}

/**
 * What happened, and where to go next.
 *
 * @param props                 Props.
 * @param props.done            The created flow and the outcome.
 * @param props.canTest         Whether the user may send tests.
 * @param props.heading         Ref for the heading, which takes the focus.
 * @param props.heading.current The heading element.
 */
function FlowCreated( {
	done,
	canTest,
	heading,
}: {
	done: Done;
	canTest: boolean;
	heading: { current: HTMLHeadingElement | null };
} ) {
	const { flow, outcome } = done;
	// A test sends the published revision.
	const testable =
		canTest && ( outcome.kind === 'on' || outcome.kind === 'published' );
	let message: string;
	switch ( outcome.kind ) {
		case 'on':
			message = __(
				'It is published and sending is on: new events send from now on.',
				'webhook-craft'
			);
			break;
		case 'issues':
			message = sprintf(
				/* translators: %d: number of problems. */
				_n(
					'It is saved as a draft. It has %d problem to fix in the editor before it can be published.',
					'It is saved as a draft. It has %d problems to fix in the editor before it can be published.',
					outcome.issues.length,
					'webhook-craft'
				),
				outcome.issues.length
			);
			break;
		case 'unpublished':
			message = sprintf(
				/* translators: %s: why publishing failed. */
				__(
					'It is saved as a draft, but publishing it failed: %s',
					'webhook-craft'
				),
				outcome.message
			);
			break;
		case 'published':
			message = sprintf(
				/* translators: %s: why turning sending on failed. */
				__(
					'It is published, but turning sending on failed: %s Turn it on in the editor when ready.',
					'webhook-craft'
				),
				outcome.message
			);
			break;
		case 'unknown':
			message = sprintf(
				/* translators: %s: what failed. */
				__(
					'Publishing it and turning sending on did not finish: %s Whether it is published and sending could not be checked; open it in the editor to see.',
					'webhook-craft'
				),
				outcome.message
			);
			break;
		default:
			message = __(
				'It is saved as a draft. Nothing is sent until you publish it and turn sending on in the editor.',
				'webhook-craft'
			);
	}

	return (
		<div className="webhook-craft-wizard webhook-craft-wizard-done">
			<h2 ref={ heading } tabIndex={ -1 }>
				{ sprintf(
					/* translators: %s: flow name. */
					__( '“%s” is created', 'webhook-craft' ),
					flow.name
				) }
			</h2>
			<p>{ message }</p>
			{ outcome.kind === 'issues' && (
				<IssueList issues={ outcome.issues } />
			) }
			<div className="webhook-craft-wizard-done-actions">
				{ testable && (
					<Button
						variant="primary"
						onClick={ () =>
							navigate( {
								view: 'flow',
								id: flow.id,
								test: true,
							} )
						}
					>
						{ __( 'Send a test now', 'webhook-craft' ) }
					</Button>
				) }
				<Button
					variant={ testable ? 'secondary' : 'primary' }
					onClick={ () => navigate( { view: 'flow', id: flow.id } ) }
				>
					{ __( 'Open in the editor', 'webhook-craft' ) }
				</Button>
				<Button
					variant="tertiary"
					onClick={ () => navigate( { view: 'flows' } ) }
				>
					{ __( 'Back to all flows', 'webhook-craft' ) }
				</Button>
			</div>
			{ testable && (
				<p className="webhook-craft-muted">
					{ __(
						'A test sends one request with sample data to your destination and shows the response. Real events send only when sending is on.',
						'webhook-craft'
					) }
				</p>
			) }
		</div>
	);
}
