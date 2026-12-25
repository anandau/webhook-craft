/**
 * WordPress dependencies
 */
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import type { Action, Field, View } from '@wordpress/dataviews/wp';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import {
	deleteFlow,
	duplicateFlow,
	flowAction,
	getFlow,
	listFlows,
} from '../api/flows';
import type {
	Catalog,
	FlowDetail,
	FlowPage,
	FlowQuery,
	FlowSummary,
	FlowView,
	FlowViewCounts,
	TriggerInfo,
} from '../api/flows';
import { CreateWithAi } from '../assistant/CreateWithAi';
import { ErrorBoundary } from '../components/ErrorBoundary';
import {
	deliveryStateLabel,
	httpReason,
	relativeTimeLabel,
	timeLabel,
} from '../labels';
import { failureMessage } from '../messages';
import { navigate } from '../router';
import { availableStarters } from '../editor/wizard';
import type { Starter } from '../editor/wizard';

const PER_PAGE = 20;

/** Delivery states that did not get through; the server's failing view uses the same. */
const NOT_DELIVERED = [ 'failed', 'unknown', 'blocked', 'preparation_failed' ];

const DEFAULT_VIEW: View = {
	type: 'table',
	search: '',
	page: 1,
	perPage: PER_PAGE,
	sort: { field: 'updated', direction: 'desc' },
	filters: [],
	fields: [ 'sending', 'status', 'route', 'activity', 'last', 'updated' ],
	titleField: 'name',
};

/** A tab of the list: all flows, or one of the server's views. */
export type FlowTab = 'all' | FlowView;

function tabLabel( tab: FlowTab ): string {
	switch ( tab ) {
		case 'enabled':
			return __( 'Enabled', 'webhook-craft' );
		case 'disabled':
			return __( 'Disabled', 'webhook-craft' );
		case 'failing':
			return __( 'Failing', 'webhook-craft' );
		case 'unpublished':
			return __( 'Unpublished edits', 'webhook-craft' );
		default:
			return __( 'All', 'webhook-craft' );
	}
}

const TABS: readonly FlowTab[] = [
	'all',
	'enabled',
	'disabled',
	'failing',
	'unpublished',
];

/**
 * The tabs to show: All always, the others while they hold a flow, and the current one so
 * it never disappears under the user.
 *
 * @param counts  Flows in each view; null when unknown.
 * @param current Current tab.
 */
export function visibleTabs(
	counts: FlowViewCounts | null,
	current: FlowTab
): FlowTab[] {
	return TABS.filter(
		( tab ) =>
			tab === 'all' ||
			tab === current ||
			( counts !== null && counts[ tab ] > 0 )
	);
}

/**
 * Whether a flow's newest live delivery did not get through, while the flow is on.
 *
 * @param flow Flow.
 */
export function isFailing( flow: FlowSummary ): boolean {
	const last = flow.deliveries?.last ?? null;
	return (
		flow.enabled && last !== null && NOT_DELIVERED.includes( last.status )
	);
}

export function statusLabel( flow: FlowSummary ): string {
	if ( ! flow.enabled ) {
		return __( 'Disabled', 'webhook-craft' );
	}

	return isFailing( flow )
		? __( 'Failing', 'webhook-craft' )
		: __( 'Enabled', 'webhook-craft' );
}

/**
 * What is waiting to be published: a flow never published, or saved edits to a published
 * one. The server keeps no draft that equals the published revision.
 *
 * @param flow Flow.
 */
export function publishState( flow: FlowSummary ): 'never' | 'edits' | null {
	if ( flow.activeRevision === null ) {
		return 'never';
	}

	return flow.hasDraft ? 'edits' : null;
}

function notDelivered( counts: Record< string, number > ): number {
	return NOT_DELIVERED.reduce(
		( sum, state ) => sum + ( counts[ state ] ?? 0 ),
		0
	);
}

export function activityLabel( flow: FlowSummary ): string {
	if ( flow.deliveries === null ) {
		return __( 'Unknown', 'webhook-craft' );
	}

	const total = Object.values( flow.deliveries.counts ).reduce(
		( sum, count ) => sum + count,
		0
	);
	if ( total === 0 ) {
		return __( 'None', 'webhook-craft' );
	}

	const failed = notDelivered( flow.deliveries.counts );
	return failed === 0
		? sprintf(
				/* translators: %d: number of deliveries. */
				_n( '%d delivery', '%d deliveries', total, 'webhook-craft' ),
				total
			)
		: sprintf(
				/* translators: 1: number of deliveries, 2: how many of them did not succeed. */
				__( '%1$d deliveries, %2$d not delivered', 'webhook-craft' ),
				total,
				failed
			);
}

/**
 * The newest live delivery in a few words: the receiver's answer when there was one,
 * otherwise the state.
 *
 * @param flow Flow.
 */
export function lastDeliveryDetail( flow: FlowSummary ): string {
	const last = flow.deliveries?.last ?? null;
	if ( last === null ) {
		return '';
	}

	if ( last.httpStatus !== null ) {
		const reason = httpReason( last.httpStatus );
		return reason === null
			? sprintf(
					/* translators: %d: HTTP status code. */
					__( 'HTTP %d', 'webhook-craft' ),
					last.httpStatus
				)
			: sprintf(
					/* translators: 1: HTTP status code, 2: what it means, such as "bad gateway". */
					__( 'HTTP %1$d, %2$s', 'webhook-craft' ),
					last.httpStatus,
					reason
				);
	}

	return deliveryStateLabel( last.status );
}

function triggerLabel(
	flow: FlowSummary,
	triggers: readonly TriggerInfo[]
): string {
	const id = flow.activeRevision?.triggerId;
	if ( id === undefined ) {
		return __( 'Not published yet', 'webhook-craft' );
	}

	return triggers.find( ( trigger ) => trigger.id === id )?.label ?? id;
}

/**
 * The view with its order set to one the server supports: names A to Z, or the most
 * recently updated first. The server has no other direction, so the list never shows one.
 *
 * @param view View.
 */
export function normalizeView( view: View ): View {
	const field = view.sort?.field === 'name' ? 'name' : 'updated';
	return {
		...view,
		sort: { field, direction: field === 'name' ? 'asc' : 'desc' },
	};
}

/**
 * The list query a DataViews view and a tab ask for: the server pages, searches, filters
 * and sorts.
 *
 * @param view View.
 * @param tab  Tab.
 */
export function queryOf( view: View, tab: FlowTab = 'all' ): FlowQuery {
	const query: FlowQuery = {
		page: view.page ?? 1,
		perPage: view.perPage ?? PER_PAGE,
		orderby: view.sort?.field === 'name' ? 'name' : 'updated',
	};
	if ( view.search !== undefined && view.search !== '' ) {
		query.search = view.search;
	}
	if ( tab !== 'all' ) {
		query.view = tab;
	}

	for ( const filter of view.filters ?? [] ) {
		if (
			filter.field === 'route' &&
			typeof filter.value === 'string' &&
			filter.value !== ''
		) {
			query.trigger = filter.value;
		}
	}

	return query;
}

/** The AI assistant, when it is ready for this user. */
export interface AssistantSetup {
	catalog: Catalog;
	providers: { id: string; name: string }[];
}

interface Props {
	client: Client;
	triggers: readonly TriggerInfo[];
	/** Offers Create with AI; null when the assistant is not ready. */
	assistant?: AssistantSetup | null;
}

export function FlowsList( { client, triggers, assistant = null }: Props ) {
	const [ creating, setCreating ] = useState( false );
	const [ view, setView ] = useState< View >( DEFAULT_VIEW );
	const [ tab, setTab ] = useState< FlowTab >( 'all' );
	const [ page, setPage ] = useState< FlowPage | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ publishing, setPublishing ] = useState< FlowSummary | null >(
		null
	);
	const [ reload, setReload ] = useState( 0 );

	const query = useMemo( () => queryOf( view, tab ), [ view, tab ] );

	useEffect( () => {
		let current = true;
		setLoading( true );
		listFlows( client, query ).then(
			( result ) => {
				if ( current ) {
					setPage( result );
					setError( null );
					setLoading( false );
				}
			},
			( failure ) => {
				if ( current ) {
					setError( failureMessage( failure ) );
					setLoading( false );
				}
			}
		);

		return () => {
			current = false;
		};
	}, [ client, query, reload ] );

	const refresh = useCallback(
		() => setReload( ( value ) => value + 1 ),
		[]
	);

	const showTab = useCallback( ( next: FlowTab ) => {
		setTab( next );
		setView( ( current ) => ( { ...current, page: 1 } ) );
	}, [] );

	const toggle = useCallback(
		async ( flow: FlowSummary ) => {
			try {
				await flowAction(
					client,
					flow.id,
					flow.lockVersion,
					flow.enabled ? 'disable' : 'enable'
				);
				setNotice(
					flow.enabled
						? sprintf(
								/* translators: %s: flow name. */
								__(
									'"%s" is off and sends nothing.',
									'webhook-craft'
								),
								flow.name
							)
						: sprintf(
								/* translators: %s: flow name. */
								__(
									'"%s" is on and sends its published version.',
									'webhook-craft'
								),
								flow.name
							)
				);
			} catch ( failure ) {
				setError( failureMessage( failure ) );
			}
			refresh();
		},
		[ client, refresh ]
	);

	const duplicate = useCallback(
		async ( flow: FlowSummary ) => {
			try {
				const copy = await duplicateFlow( client, flow.id );
				setNotice(
					sprintf(
						/* translators: %s: name of the new copy. */
						__(
							'Created "%s". It is off and not published until you publish it.',
							'webhook-craft'
						),
						copy.name
					)
				);
			} catch ( failure ) {
				setError( failureMessage( failure ) );
			}
			refresh();
		},
		[ client, refresh ]
	);

	const fields: Array< Field< FlowSummary > > = useMemo(
		() => [
			{
				id: 'name',
				label: __( 'Name', 'webhook-craft' ),
				enableHiding: false,
				enableSorting: true,
				enableGlobalSearch: true,
				getValue: ( { item } ) => item.name,
				render: ( { item } ) => (
					<Button
						variant="link"
						className="webhook-craft-flow-name"
						onClick={ () =>
							navigate( { view: 'flow', id: item.id } )
						}
					>
						{ item.name }
					</Button>
				),
			},
			{
				id: 'sending',
				label: __( 'On', 'webhook-craft' ),
				enableSorting: false,
				enableHiding: false,
				getValue: ( { item } ) => ( item.enabled ? 'on' : 'off' ),
				render: ( { item } ) => (
					<button
						type="button"
						role="switch"
						className="webhook-craft-switch"
						aria-checked={ item.enabled }
						disabled={ item.activeRevision === null }
						aria-label={ sprintf(
							/* translators: %s: flow name. */
							__( 'Send events for "%s"', 'webhook-craft' ),
							item.name
						) }
						title={
							item.activeRevision === null
								? __(
										'Publish the flow before turning it on.',
										'webhook-craft'
									)
								: undefined
						}
						onClick={ () => void toggle( item ) }
					/>
				),
			},
			{
				id: 'status',
				label: __( 'Status', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => statusLabel( item ),
				render: ( { item } ) => (
					<FlowStatus
						flow={ item }
						onPublish={ () => setPublishing( item ) }
					/>
				),
			},
			{
				id: 'route',
				label: __( 'When → Where', 'webhook-craft' ),
				enableSorting: false,
				elements: triggers.map( ( trigger ) => ( {
					value: trigger.id,
					label: trigger.label,
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => item.activeRevision?.triggerId ?? '',
				render: ( { item } ) => (
					<span className="webhook-craft-flow-route">
						<span>{ triggerLabel( item, triggers ) }</span>
						<span className="webhook-craft-muted">
							{ '→ ' }
							{ item.destinationHost ?? '—' }
						</span>
					</span>
				),
			},
			{
				id: 'activity',
				label: __( 'Last 7 days', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => activityLabel( item ),
				render: ( { item } ) => <Activity flow={ item } />,
			},
			{
				id: 'last',
				label: __( 'Last delivery', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => item.deliveries?.last?.at ?? '',
				render: ( { item } ) => <LastDelivery flow={ item } />,
			},
			{
				id: 'updated',
				label: __( 'Updated', 'webhook-craft' ),
				enableSorting: true,
				getValue: ( { item } ) => item.updatedAt ?? '',
				render: ( { item } ) => (
					<span title={ timeLabel( item.updatedAt ) }>
						{ relativeTimeLabel( item.updatedAt ) }
					</span>
				),
			},
		],
		[ triggers, toggle ]
	);

	const actions: Array< Action< FlowSummary > > = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit', 'webhook-craft' ),
				isPrimary: true,
				callback: ( [ item ] ) => {
					if ( item !== undefined ) {
						navigate( { view: 'flow', id: item.id } );
					}
				},
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'webhook-craft' ),
				callback: ( [ item ] ) => {
					if ( item !== undefined ) {
						void duplicate( item );
					}
				},
			},
			{
				id: 'deliveries',
				label: __( 'View deliveries', 'webhook-craft' ),
				isEligible: ( item ) => item.activeRevision !== null,
				callback: ( [ item ] ) => {
					if ( item !== undefined ) {
						navigate( { view: 'deliveries', flow: item.id } );
					}
				},
			},
			{
				id: 'delete',
				label: __( 'Delete', 'webhook-craft' ),
				isDestructive: true,
				modalHeader: __( 'Delete flow', 'webhook-craft' ),
				RenderModal: ( { items, closeModal } ) => (
					<DeleteConfirm
						flow={ items[ 0 ] }
						onCancel={ () => closeModal?.() }
						onConfirm={ async ( flow ) => {
							try {
								await deleteFlow(
									client,
									flow.id,
									flow.lockVersion
								);
								setNotice(
									__( 'Flow deleted.', 'webhook-craft' )
								);
							} catch ( failure ) {
								setError( failureMessage( failure ) );
							}
							closeModal?.();
							refresh();
						} }
					/>
				),
			},
		],
		[ client, refresh, duplicate ]
	);

	const items = page?.items ?? [];
	const counts = page?.views ?? null;
	const filtered =
		query.search !== undefined ||
		query.trigger !== undefined ||
		query.view !== undefined;

	return (
		<div className="webhook-craft-flows">
			<div className="webhook-craft-screen-header">
				<h1>{ __( 'Flows', 'webhook-craft' ) }</h1>
				<div className="webhook-craft-screen-actions">
					{ assistant !== null && (
						<Button
							variant="secondary"
							onClick={ () => setCreating( true ) }
						>
							{ __( 'Create with AI', 'webhook-craft' ) }
						</Button>
					) }
					<Button
						variant="primary"
						onClick={ () => navigate( { view: 'new' } ) }
					>
						{ __( 'Add flow', 'webhook-craft' ) }
					</Button>
				</div>
			</div>
			{ creating && assistant !== null && (
				<CreateWithAi
					client={ client }
					catalog={ assistant.catalog }
					providers={ assistant.providers }
					onClose={ () => setCreating( false ) }
				/>
			) }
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
			{ ! loading && page !== null && page.total === 0 && ! filtered ? (
				<EmptyState
					triggers={ triggers }
					onCreateWithAi={
						assistant === null ? null : () => setCreating( true )
					}
				/>
			) : (
				<>
					{ counts !== null && counts.all > 0 && (
						<Summary counts={ counts } onShow={ showTab } />
					) }
					<div
						className="webhook-craft-view-tabs"
						role="group"
						aria-label={ __( 'Show flows', 'webhook-craft' ) }
					>
						{ visibleTabs( counts, tab ).map( ( each ) => (
							<button
								type="button"
								key={ each }
								className="webhook-craft-view-tab"
								aria-pressed={ each === tab }
								onClick={ () => showTab( each ) }
							>
								{ tabLabel( each ) }
								{ counts !== null && (
									<span className="webhook-craft-view-tab-count">
										{ ` (${ counts[ each ] })` }
									</span>
								) }
							</button>
						) ) }
					</div>
					<ErrorBoundary
						fallback={
							<FallbackTable
								items={ items }
								triggers={ triggers }
								loading={ loading }
								page={ query.page }
								totalPages={ page?.totalPages ?? 1 }
								onPage={ ( next ) =>
									setView( { ...view, page: next } )
								}
							/>
						}
					>
						<DataViews< FlowSummary >
							data={ items }
							fields={ fields }
							view={ view }
							onChangeView={ ( next ) =>
								setView( normalizeView( next ) )
							}
							actions={ actions }
							isLoading={ loading }
							getItemId={ ( item ) => String( item.id ) }
							paginationInfo={ {
								totalItems: page?.total ?? 0,
								totalPages: page?.totalPages ?? 1,
							} }
							defaultLayouts={ { table: {} } }
							searchLabel={ __(
								'Search flows',
								'webhook-craft'
							) }
						/>
						<p className="webhook-craft-range">
							{ rangeText(
								query.page,
								query.perPage,
								page?.total ?? 0
							) }
						</p>
					</ErrorBoundary>
				</>
			) }
			{ publishing !== null && (
				<PublishConfirm
					client={ client }
					flow={ publishing }
					onClose={ () => setPublishing( null ) }
					onPublished={ ( name ) => {
						setPublishing( null );
						setNotice(
							sprintf(
								/* translators: %s: flow name. */
								__( 'Published "%s".', 'webhook-craft' ),
								name
							)
						);
						refresh();
					} }
				/>
			) }
		</div>
	);
}

/**
 * "Showing 21–40 of 48 flows".
 *
 * @param page    Page, from 1.
 * @param perPage Flows per page.
 * @param total   Flows in all pages.
 */
export function rangeText(
	page: number,
	perPage: number,
	total: number
): string {
	if ( total === 0 ) {
		return __( 'No flows match.', 'webhook-craft' );
	}

	const first = ( page - 1 ) * perPage + 1;
	return sprintf(
		/* translators: 1: first flow shown, 2: last flow shown, 3: number of flows. */
		_n(
			'Showing %1$d–%2$d of %3$d flow',
			'Showing %1$d–%2$d of %3$d flows',
			total,
			'webhook-craft'
		),
		Math.min( first, total ),
		Math.min( page * perPage, total ),
		total
	);
}

function Summary( {
	counts,
	onShow,
}: {
	counts: FlowViewCounts;
	onShow: ( tab: FlowTab ) => void;
} ) {
	return (
		<div className="webhook-craft-summary">
			<Button
				className="webhook-craft-stat"
				onClick={ () => onShow( 'all' ) }
			>
				<strong>{ counts.all }</strong>
				<span>
					{ counts.all === 1
						? __( 'flow', 'webhook-craft' )
						: __( 'flows', 'webhook-craft' ) }
				</span>
			</Button>
			<Button
				className="webhook-craft-stat"
				onClick={ () => onShow( 'enabled' ) }
			>
				<strong>{ counts.enabled }</strong>
				<span>{ __( 'enabled', 'webhook-craft' ) }</span>
			</Button>
			{ counts.failing > 0 && (
				<Button
					className="webhook-craft-stat is-failing"
					onClick={ () => onShow( 'failing' ) }
				>
					<strong>{ counts.failing }</strong>
					<span>
						{ __(
							'failing: last delivery not delivered',
							'webhook-craft'
						) }
					</span>
				</Button>
			) }
			{ counts.unpublished > 0 && (
				<Button
					className="webhook-craft-stat is-unpublished"
					onClick={ () => onShow( 'unpublished' ) }
				>
					<strong>{ counts.unpublished }</strong>
					<span>
						{ __( 'with unpublished edits', 'webhook-craft' ) }
					</span>
				</Button>
			) }
			{ counts.failing === 0 && counts.unpublished === 0 && (
				<div className="webhook-craft-stat is-healthy" role="status">
					<strong>
						{ __(
							'All flows delivering normally',
							'webhook-craft'
						) }
					</strong>
					<span>
						{ __(
							'No failed deliveries and no unpublished edits.',
							'webhook-craft'
						) }
					</span>
				</div>
			) }
		</div>
	);
}

function FlowStatus( {
	flow,
	onPublish,
}: {
	flow: FlowSummary;
	onPublish: () => void;
} ) {
	const waiting = publishState( flow );
	let tone = 'is-off';
	if ( flow.enabled ) {
		tone = isFailing( flow ) ? 'is-failing' : 'is-on';
	}

	return (
		<span className="webhook-craft-flow-status">
			<span className={ `webhook-craft-badge ${ tone }` }>
				{ statusLabel( flow ) }
			</span>
			{ waiting !== null && (
				<span className="webhook-craft-pending">
					{ waiting === 'never'
						? __( 'Never published', 'webhook-craft' )
						: __( 'Unpublished edits', 'webhook-craft' ) }
					{ flow.hasDraft && (
						<Button variant="link" onClick={ onPublish }>
							{ __( 'Publish', 'webhook-craft' ) }
						</Button>
					) }
				</span>
			) }
		</span>
	);
}

function Activity( { flow }: { flow: FlowSummary } ) {
	if ( flow.deliveries === null ) {
		return <span>{ __( 'Unknown', 'webhook-craft' ) }</span>;
	}

	const total = Object.values( flow.deliveries.counts ).reduce(
		( sum, count ) => sum + count,
		0
	);
	if ( total === 0 ) {
		return (
			<span className="webhook-craft-muted">
				{ __( 'None', 'webhook-craft' ) }
			</span>
		);
	}

	const failed = notDelivered( flow.deliveries.counts );
	return (
		<span className="webhook-craft-activity">
			<Button
				variant="link"
				onClick={ () =>
					navigate( { view: 'deliveries', flow: flow.id } )
				}
			>
				{ sprintf(
					/* translators: %d: number of deliveries, in any state. */
					_n(
						'%d delivery',
						'%d deliveries',
						total,
						'webhook-craft'
					),
					total
				) }
			</Button>
			{ failed > 0 && (
				<Button
					variant="link"
					isDestructive
					onClick={ () =>
						navigate( { view: 'deliveries', flow: flow.id } )
					}
				>
					{ sprintf(
						/* translators: %d: number of deliveries that did not get through. */
						__( '%d not delivered', 'webhook-craft' ),
						failed
					) }
				</Button>
			) }
		</span>
	);
}

function LastDelivery( { flow }: { flow: FlowSummary } ) {
	// Null when the history could not be read: unknown, not empty.
	if ( flow.deliveries === null ) {
		return <span>{ __( 'Unknown', 'webhook-craft' ) }</span>;
	}

	const last = flow.deliveries.last;
	if ( last === null ) {
		return (
			<span className="webhook-craft-muted">
				{ __( 'Nothing sent yet', 'webhook-craft' ) }
			</span>
		);
	}

	const failed = NOT_DELIVERED.includes( last.status );
	let mark = '…';
	if ( last.status === 'delivered' ) {
		mark = '✓';
	} else if ( failed ) {
		mark = '✗';
	}

	return (
		<span className={ `webhook-craft-last${ failed ? ' is-failed' : '' }` }>
			<span title={ timeLabel( last.at ) }>
				<span aria-hidden="true">{ mark } </span>
				{ relativeTimeLabel( last.at ) }
			</span>
			<span className="webhook-craft-muted">
				{ lastDeliveryDetail( flow ) }
			</span>
		</span>
	);
}

/**
 * Examples that start the add-flow wizard with their trigger chosen; only those whose
 * trigger this site offers are shown.
 */
function starters(): Starter[] {
	return [
		{
			trigger: 'wc.order.paid',
			title: __( 'Send paid orders', 'webhook-craft' ),
			text: __(
				'When an order is paid, send it to a CRM, ERP or fulfilment app.',
				'webhook-craft'
			),
		},
		{
			trigger: 'wp.post.published',
			title: __( 'Send new posts', 'webhook-craft' ),
			text: __(
				'When a post is published, send it to a newsletter, search index or chat channel.',
				'webhook-craft'
			),
		},
		{
			trigger: 'wp.user.registered',
			title: __( 'Send new sign-ups', 'webhook-craft' ),
			text: __(
				'When someone registers, send them to a mailing list or CRM.',
				'webhook-craft'
			),
		},
	];
}

function EmptyState( {
	triggers,
	onCreateWithAi,
}: {
	triggers: readonly TriggerInfo[];
	onCreateWithAi: ( () => void ) | null;
} ) {
	const examples = availableStarters( { triggers }, starters() );
	return (
		<div className="webhook-craft-empty">
			<h2>{ __( 'No flows yet', 'webhook-craft' ) }</h2>
			<p>
				{ __(
					'A flow watches for an event on this site (the trigger), builds a JSON payload from it, and sends it to a web address you choose. New flows start disabled and send nothing until you publish and enable them.',
					'webhook-craft'
				) }
			</p>
			<Button
				variant="primary"
				onClick={ () => navigate( { view: 'new' } ) }
			>
				{ __( 'Add your first flow', 'webhook-craft' ) }
			</Button>
			{ onCreateWithAi !== null && (
				<>
					{ ' ' }
					<Button variant="secondary" onClick={ onCreateWithAi }>
						{ __(
							'Describe it to the AI assistant',
							'webhook-craft'
						) }
					</Button>
				</>
			) }
			{ examples.length > 0 && (
				<>
					<h3>
						{ __( 'Or start from an example', 'webhook-craft' ) }
					</h3>
					<ul className="webhook-craft-starters">
						{ examples.map( ( example ) => (
							<li key={ example.trigger }>
								<button
									type="button"
									className="webhook-craft-starter"
									onClick={ () =>
										navigate( {
											view: 'new',
											trigger: example.trigger,
										} )
									}
								>
									<strong>{ example.title }</strong>
									<span className="webhook-craft-muted">
										{ example.text }
									</span>
								</button>
							</li>
						) ) }
					</ul>
				</>
			) }
		</div>
	);
}

/**
 * Publishing saved edits from the list: what goes live, and whether the flow is sending.
 * A draft with issues is not offered for publishing here; the editor shows what to fix.
 *
 * @param props             Props.
 * @param props.client      Client.
 * @param props.flow        Flow.
 * @param props.onClose     Closes without publishing.
 * @param props.onPublished Called with the flow name once published.
 */
function PublishConfirm( {
	client,
	flow,
	onClose,
	onPublished,
}: {
	client: Client;
	flow: FlowSummary;
	onClose: () => void;
	onPublished: ( name: string ) => void;
} ) {
	const [ detail, setDetail ] = useState< FlowDetail | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let current = true;
		getFlow( client, flow.id ).then(
			( read ) => {
				if ( current ) {
					setDetail( read );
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
	}, [ client, flow.id ] );

	const publish = async ( read: FlowDetail ) => {
		setBusy( true );
		try {
			await flowAction( client, read.id, read.lockVersion, 'publish' );
			onPublished( read.name );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
			setBusy( false );
		}
	};

	let body = <Spinner />;
	if ( detail !== null && detail.issues.length > 0 ) {
		body = (
			<p>
				{ sprintf(
					/* translators: %d: number of problems. */
					_n(
						'The saved edits have %d problem to fix before they can be published.',
						'The saved edits have %d problems to fix before they can be published.',
						detail.issues.length,
						'webhook-craft'
					),
					detail.issues.length
				) }
			</p>
		);
	} else if ( detail !== null ) {
		body = (
			<p>
				{ detail.enabled
					? __(
							'The flow is on, so the next event is sent with these edits.',
							'webhook-craft'
						)
					: __(
							'The flow is off. Publishing does not turn it on.',
							'webhook-craft'
						) }
			</p>
		);
	}

	return (
		<Modal
			className="webhook-craft-modal"
			title={ sprintf(
				/* translators: %s: flow name. */
				__( 'Publish "%s"?', 'webhook-craft' ),
				flow.name
			) }
			onRequestClose={ onClose }
		>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ body }
			<div className="webhook-craft-modal-actions">
				<Button
					variant="secondary"
					onClick={ () => navigate( { view: 'flow', id: flow.id } ) }
					disabled={ busy }
				>
					{ __( 'Open in the editor', 'webhook-craft' ) }
				</Button>
				{ detail !== null && detail.issues.length === 0 && (
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy }
						onClick={ () => void publish( detail ) }
					>
						{ __( 'Publish', 'webhook-craft' ) }
					</Button>
				) }
			</div>
		</Modal>
	);
}

function DeleteConfirm( {
	flow,
	onCancel,
	onConfirm,
}: {
	flow: FlowSummary | undefined;
	onCancel: () => void;
	onConfirm: ( flow: FlowSummary ) => Promise< void >;
} ) {
	const [ busy, setBusy ] = useState( false );
	if ( flow === undefined ) {
		return <></>;
	}

	return (
		<div>
			<p>
				{ sprintf(
					/* translators: %s: flow name. */
					__(
						'Delete "%s"? It stops sending, and deliveries still waiting are cancelled. Its delivery history is kept.',
						'webhook-craft'
					),
					flow.name
				) }
			</p>
			<div className="webhook-craft-modal-actions">
				<Button
					variant="secondary"
					onClick={ onCancel }
					disabled={ busy }
				>
					{ __( 'Cancel', 'webhook-craft' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					onClick={ () => {
						setBusy( true );
						void onConfirm( flow );
					} }
				>
					{ __( 'Delete', 'webhook-craft' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The list without DataViews: the same flows and paging, built from WordPress's own
 * components (ADR-0022 §5).
 *
 * @param props            Props.
 * @param props.items      Flows on the page.
 * @param props.triggers   Triggers, for labels.
 * @param props.loading    Whether a page is loading.
 * @param props.page       Current page.
 * @param props.totalPages Pages.
 * @param props.onPage     Moves to a page.
 */
export function FallbackTable( {
	items,
	triggers,
	loading,
	page,
	totalPages,
	onPage,
}: {
	items: readonly FlowSummary[];
	triggers: readonly TriggerInfo[];
	loading: boolean;
	page: number;
	totalPages: number;
	onPage: ( page: number ) => void;
} ) {
	return (
		<div className="webhook-craft-fallback-table">
			{ loading && <Spinner /> }
			<table className="widefat striped">
				<thead>
					<tr>
						<th scope="col">{ __( 'Name', 'webhook-craft' ) }</th>
						<th scope="col">{ __( 'Status', 'webhook-craft' ) }</th>
						<th scope="col">
							{ __( 'When → Where', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Last 7 days', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Last delivery', 'webhook-craft' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( item ) => (
						<tr key={ item.id }>
							<td>
								<Button
									variant="link"
									onClick={ () =>
										navigate( {
											view: 'flow',
											id: item.id,
										} )
									}
								>
									{ item.name }
								</Button>
							</td>
							<td>{ statusLabel( item ) }</td>
							<td>
								{ triggerLabel( item, triggers ) }
								{ ' → ' }
								{ item.destinationHost ?? '—' }
							</td>
							<td>{ activityLabel( item ) }</td>
							<td>{ lastDeliveryDetail( item ) || '—' }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<div className="webhook-craft-pagination">
				<Button
					variant="secondary"
					disabled={ page <= 1 }
					onClick={ () => onPage( page - 1 ) }
				>
					{ __( 'Previous', 'webhook-craft' ) }
				</Button>
				<span>
					{ sprintf(
						/* translators: 1: current page, 2: number of pages. */
						__( 'Page %1$d of %2$d', 'webhook-craft' ),
						page,
						totalPages
					) }
				</span>
				<Button
					variant="secondary"
					disabled={ page >= totalPages }
					onClick={ () => onPage( page + 1 ) }
				>
					{ __( 'Next', 'webhook-craft' ) }
				</Button>
			</div>
		</div>
	);
}
