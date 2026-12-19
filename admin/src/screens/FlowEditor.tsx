/**
 * WordPress dependencies
 */
import {
	Button,
	Notice,
	Spinner,
	TabPanel,
	TextControl,
} from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client, ErrorDetail } from '../api/client';
import { ApiError } from '../api/client';
import { flowAction, getFlow, saveFlow } from '../api/flows';
import type { Capabilities } from '../boot';
import type { Catalog, FlowDetail, FlowSummary } from '../api/flows';
import { IssueList } from '../components/IssueList';
import { JsonTextField } from '../components/JsonTextField';
import { JsonObject, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { failureMessage } from '../messages';
import { navigate } from '../router';
import { DeliveryTab, DestinationTab, TriggerTab } from '../editor/tabs';
import {
	issuesByTab,
	readDefinition,
	starterDefinition,
} from '../editor/model';
import type { TabName } from '../editor/model';
import { PreviewPanel } from './PreviewPanel';

interface Props {
	client: Client;
	catalog: Catalog;
	capabilities: Capabilities;
	id: number;
}

interface Loaded {
	flow: FlowDetail;
	/** The definition as the editor holds it; null when the stored text is not readable here. */
	root: JsonObject | null;
	/** Compact text of the definition last read or saved, to tell whether there are changes. */
	saved: string;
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
		saved:
			flow.definition === null || root === null
				? ''
				: stringifyJson( root ),
		name: flow.name,
	};
}

export function FlowEditor( { client, catalog, capabilities, id }: Props ) {
	const [ state, setState ] = useState< Loaded | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState< string | null >( null );
	const [ invalid, setInvalid ] = useState< ReadonlySet< TabName > >(
		new Set()
	);
	const [ previewing, setPreviewing ] = useState( false );
	const [ generation, setGeneration ] = useState( 0 );

	useEffect( () => {
		let current = true;
		getFlow( client, id ).then(
			( flow ) => {
				if ( current ) {
					setState( load( flow, catalog ) );
					setInvalid( new Set() );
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
	const blocked = invalid.size > 0;

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}

		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const update = useCallback( ( root: JsonObject ) => {
		setState( ( previous ) =>
			previous === null ? previous : { ...previous, root }
		);
	}, [] );

	const flag = useCallback( ( tab: TabName, bad: boolean ) => {
		setInvalid( ( previous ) => {
			if ( previous.has( tab ) === bad ) {
				return previous;
			}
			const next = new Set( previous );
			if ( bad ) {
				next.add( tab );
			} else {
				next.delete( tab );
			}
			return next;
		} );
	}, [] );

	/**
	 * Sets one top-level part from its JSON text field, or flags it while the text is not
	 * accepted.
	 */
	const setPart = useCallback(
		( tab: TabName, value: JsonValue | null ) => {
			flag( tab, value === null );
			if ( value !== null ) {
				setState( ( previous ) =>
					previous === null || previous.root === null
						? previous
						: {
								...previous,
								root: previous.root.with( tab, value ),
							}
				);
			}
		},
		[ flag ]
	);

	const applySummary = (
		summary: FlowSummary,
		issues?: ErrorDetail[],
		saved?: string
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
							definitionSource:
								saved === undefined
									? previous.flow.definitionSource
									: 'draft',
						},
						saved: saved ?? previous.saved,
						name: summary.name,
					}
		);
	};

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
				await flowAction( client, flow.id, flow.lockVersion, 'publish' )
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

	const canPublish = flow.hasDraft && ! dirty && flow.issues.length === 0;

	return (
		<div
			className={ `webhook-craft-editor${ previewing ? ' is-previewing' : '' }` }
		>
			<div className="webhook-craft-screen-header">
				<Button
					variant="link"
					onClick={ () => navigate( { view: 'flows' } ) }
				>
					{ __( '← All flows', 'webhook-craft' ) }
				</Button>
			</div>
			<div className="webhook-craft-editor-header">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Flow name', 'webhook-craft' ) }
					value={ state.name }
					maxLength={ 191 }
					onChange={ ( name: string ) =>
						setState( { ...state, name } )
					}
				/>
				<ul className="webhook-craft-flow-state">
					<li>
						{ flow.enabled
							? __( 'Enabled', 'webhook-craft' )
							: __( 'Disabled', 'webhook-craft' ) }
					</li>
					<li>
						{ flow.activeRevision === null
							? __( 'Never published', 'webhook-craft' )
							: sprintf(
									/* translators: %d: revision number. */
									__(
										'Published revision %d',
										'webhook-craft'
									),
									flow.activeRevision.revisionNo
								) }
					</li>
					{ flow.hasDraft && (
						<li>{ __( 'Draft saved', 'webhook-craft' ) }</li>
					) }
					{ dirty && (
						<li>{ __( 'Unsaved changes', 'webhook-craft' ) }</li>
					) }
				</ul>
				<div className="webhook-craft-editor-actions">
					<Button
						variant="secondary"
						onClick={ save }
						isBusy={ busy === 'save' }
						disabled={
							busy !== null ||
							root === null ||
							blocked ||
							( ! dirty && flow.hasDraft )
						}
					>
						{ __( 'Save draft', 'webhook-craft' ) }
					</Button>
					<Button
						variant="primary"
						onClick={ publish }
						isBusy={ busy === 'publish' }
						disabled={ busy !== null || ! canPublish }
					>
						{ __( 'Publish', 'webhook-craft' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ toggle }
						isBusy={ busy === 'toggle' }
						disabled={
							busy !== null || flow.activeRevision === null
						}
					>
						{ flow.enabled
							? __( 'Disable', 'webhook-craft' )
							: __( 'Enable', 'webhook-craft' ) }
					</Button>
					<Button
						variant="tertiary"
						onClick={ () => setPreviewing( ! previewing ) }
					>
						{ previewing
							? __( 'Close preview', 'webhook-craft' )
							: __( 'Preview', 'webhook-craft' ) }
					</Button>
				</div>
				<p className="description">
					{ __(
						'Saving and preview never send anything. Publishing creates a new revision without enabling the flow; only an enabled flow sends.',
						'webhook-craft'
					) }
				</p>
			</div>
			{ error !== null && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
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
						'Fix the JSON marked below before saving.',
						'webhook-craft'
					) }
				</Notice>
			) }
			<IssueList issues={ grouped.general } />
			<div className="webhook-craft-editor-body">
				<div className="webhook-craft-editor-main">
					{ root === null ? (
						<Notice status="error" isDismissible={ false }>
							{ __(
								'This definition cannot be shown in the editor. It is kept unchanged; publishing and enabling still work.',
								'webhook-craft'
							) }
						</Notice>
					) : (
						<TabPanel
							key={ generation }
							className="webhook-craft-tabs"
							tabs={ [
								{
									name: 'trigger',
									title: tabTitle(
										__( 'Trigger', 'webhook-craft' ),
										grouped.trigger.length
									),
								},
								{
									name: 'conditions',
									title: tabTitle(
										__( 'Conditions', 'webhook-craft' ),
										grouped.conditions.length
									),
								},
								{
									name: 'payload',
									title: tabTitle(
										__( 'Payload', 'webhook-craft' ),
										grouped.payload.length
									),
								},
								{
									name: 'destination',
									title: tabTitle(
										__( 'Destination', 'webhook-craft' ),
										grouped.destination.length
									),
								},
								{
									name: 'delivery',
									title: tabTitle(
										__( 'Delivery', 'webhook-craft' ),
										grouped.delivery.length
									),
								},
							] }
						>
							{ ( tab ) => {
								const name = tab.name as TabName;
								return (
									<div className="webhook-craft-tab">
										<IssueList issues={ grouped[ name ] } />
										{ name === 'trigger' && (
											<TriggerTab
												root={ root }
												catalog={ catalog }
												onChange={ update }
												onInvalid={ ( bad ) =>
													flag( 'trigger', bad )
												}
											/>
										) }
										{ name === 'conditions' && (
											<JsonTextField
												label={ __(
													'Conditions (JSON)',
													'webhook-craft'
												) }
												help={ __(
													'null sends for every event; a condition group limits which events send. A visual builder follows in a later update.',
													'webhook-craft'
												) }
												value={
													root.get( 'conditions' ) ??
													null
												}
												onChange={ ( value ) =>
													setPart(
														'conditions',
														value
													)
												}
											/>
										) }
										{ name === 'payload' && (
											<JsonTextField
												label={ __(
													'Payload (JSON)',
													'webhook-craft'
												) }
												help={ __(
													'The payload tree the flow builds. Use Preview to see the JSON it produces. A visual builder follows in a later update.',
													'webhook-craft'
												) }
												value={
													root.get( 'payload' ) ??
													null
												}
												rows={ 24 }
												onChange={ ( value ) =>
													setPart( 'payload', value )
												}
											/>
										) }
										{ name === 'destination' && (
											<DestinationTab
												root={ root }
												catalog={ catalog }
												client={ client }
												canListCredentials={
													capabilities.manageCredentials
												}
												onChange={ update }
												onInvalid={ ( bad ) =>
													flag( 'destination', bad )
												}
											/>
										) }
										{ name === 'delivery' && (
											<DeliveryTab
												root={ root }
												catalog={ catalog }
												onChange={ update }
											/>
										) }
									</div>
								);
							} }
						</TabPanel>
					) }
				</div>
				{ previewing && (
					<PreviewPanel
						client={ client }
						flow={ flow }
						triggerId={
							root === null
								? ( flow.activeRevision?.triggerId ?? '' )
								: textOf( root )
						}
						unsaved={
							dirty && root !== null && ! blocked ? text : null
						}
						onClose={ () => setPreviewing( false ) }
					/>
				) }
			</div>
		</div>
	);
}

function textOf( root: JsonObject ): string {
	const trigger = root.get( 'trigger' );
	const id = trigger instanceof JsonObject ? trigger.get( 'id' ) : undefined;
	return typeof id === 'string' ? id : '';
}

function tabTitle( title: string, issues: number ): string {
	return issues === 0
		? title
		: sprintf(
				/* translators: 1: tab name, 2: number of issues. */
				__( '%1$s (%2$d)', 'webhook-craft' ),
				title,
				issues
			);
}
