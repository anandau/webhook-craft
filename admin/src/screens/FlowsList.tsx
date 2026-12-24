/**
 * WordPress dependencies
 */
import {
	Button,
	Modal,
	Notice,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import type { Action, Field, View } from '@wordpress/dataviews/wp';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { createFlow, deleteFlow, flowAction, listFlows } from '../api/flows';
import type {
	FlowPage,
	FlowQuery,
	FlowSummary,
	TriggerInfo,
} from '../api/flows';
import { ErrorBoundary } from '../components/ErrorBoundary';
import { timeLabel } from '../labels';
import { failureMessage } from '../messages';
import { navigate } from '../router';

const PER_PAGE = 20;

const DEFAULT_VIEW: View = {
	type: 'table',
	search: '',
	page: 1,
	perPage: PER_PAGE,
	sort: { field: 'updated', direction: 'desc' },
	filters: [],
	fields: [ 'status', 'trigger', 'destination', 'activity', 'updated' ],
	titleField: 'name',
};

export function statusLabel( flow: FlowSummary ): string {
	if ( flow.enabled ) {
		return __( 'Enabled', 'webhook-craft' );
	}

	return flow.activeRevision === null
		? __( 'Draft only', 'webhook-craft' )
		: __( 'Disabled', 'webhook-craft' );
}

export function activityLabel( flow: FlowSummary ): string {
	if ( flow.deliveries === null ) {
		return __( 'Unknown', 'webhook-craft' );
	}

	const total = Object.values( flow.deliveries.counts ).reduce(
		( sum, count ) => sum + count,
		0
	);
	const failed =
		( flow.deliveries.counts.failed ?? 0 ) +
		( flow.deliveries.counts.unknown ?? 0 ) +
		( flow.deliveries.counts.blocked ?? 0 );
	if ( total === 0 ) {
		return __( 'None', 'webhook-craft' );
	}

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

function triggerLabel(
	flow: FlowSummary,
	triggers: readonly TriggerInfo[]
): string {
	const id = flow.activeRevision?.triggerId;
	if ( id === undefined ) {
		return '—';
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
 * The list query a DataViews view asks for: the server pages, searches, filters and sorts.
 *
 * @param view View.
 */
export function queryOf( view: View ): FlowQuery {
	const query: FlowQuery = {
		page: view.page ?? 1,
		perPage: view.perPage ?? PER_PAGE,
		orderby: view.sort?.field === 'name' ? 'name' : 'updated',
	};
	if ( view.search !== undefined && view.search !== '' ) {
		query.search = view.search;
	}

	for ( const filter of view.filters ?? [] ) {
		if (
			filter.field === 'status' &&
			( filter.value === 'enabled' || filter.value === 'disabled' )
		) {
			query.enabled = filter.value === 'enabled';
		}
		if (
			filter.field === 'trigger' &&
			typeof filter.value === 'string' &&
			filter.value !== ''
		) {
			query.trigger = filter.value;
		}
	}

	return query;
}

interface Props {
	client: Client;
	triggers: readonly TriggerInfo[];
}

export function FlowsList( { client, triggers }: Props ) {
	const [ view, setView ] = useState< View >( DEFAULT_VIEW );
	const [ page, setPage ] = useState< FlowPage | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ creating, setCreating ] = useState( false );
	const [ reload, setReload ] = useState( 0 );

	const query = useMemo( () => queryOf( view ), [ view ] );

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
						? __( 'Flow disabled.', 'webhook-craft' )
						: __( 'Flow enabled.', 'webhook-craft' )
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
						onClick={ () =>
							navigate( { view: 'flow', id: item.id } )
						}
					>
						{ item.name }
					</Button>
				),
			},
			{
				id: 'status',
				label: __( 'Status', 'webhook-craft' ),
				enableSorting: false,
				elements: [
					{
						value: 'enabled',
						label: __( 'Enabled', 'webhook-craft' ),
					},
					{
						value: 'disabled',
						label: __( 'Disabled', 'webhook-craft' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) =>
					item.enabled ? 'enabled' : 'disabled',
				render: ( { item } ) => (
					<span>
						{ statusLabel( item ) }
						{ item.hasDraft && item.activeRevision !== null && (
							<em>
								{ ' ' }
								{ __(
									'(unpublished changes)',
									'webhook-craft'
								) }
							</em>
						) }
					</span>
				),
			},
			{
				id: 'trigger',
				label: __( 'Trigger', 'webhook-craft' ),
				enableSorting: false,
				elements: triggers.map( ( trigger ) => ( {
					value: trigger.id,
					label: trigger.label,
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => item.activeRevision?.triggerId ?? '',
				render: ( { item } ) => (
					<span>{ triggerLabel( item, triggers ) }</span>
				),
			},
			{
				id: 'destination',
				label: __( 'Sends to', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => item.destinationHost ?? '',
				render: ( { item } ) => (
					<span>{ item.destinationHost ?? '—' }</span>
				),
			},
			{
				id: 'activity',
				label: __( 'Last 7 days', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => activityLabel( item ),
			},
			{
				id: 'updated',
				label: __( 'Updated', 'webhook-craft' ),
				enableSorting: true,
				getValue: ( { item } ) => item.updatedAt ?? '',
				render: ( { item } ) => (
					<span>{ timeLabel( item.updatedAt ) }</span>
				),
			},
		],
		[ triggers ]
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
				id: 'toggle',
				label: __( 'Enable or disable', 'webhook-craft' ),
				isEligible: ( item ) => item.activeRevision !== null,
				callback: ( [ item ] ) => {
					if ( item !== undefined ) {
						void toggle( item );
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
		[ client, refresh, toggle ]
	);

	const items = page?.items ?? [];

	return (
		<div className="webhook-craft-flows">
			<div className="webhook-craft-screen-header">
				<h1>{ __( 'Flows', 'webhook-craft' ) }</h1>
				<Button variant="primary" onClick={ () => setCreating( true ) }>
					{ __( 'Add flow', 'webhook-craft' ) }
				</Button>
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
			{ ! loading &&
			page !== null &&
			page.total === 0 &&
			query.search === undefined &&
			query.enabled === undefined &&
			query.trigger === undefined ? (
				<EmptyState onCreate={ () => setCreating( true ) } />
			) : (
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
						searchLabel={ __( 'Search flows', 'webhook-craft' ) }
					/>
				</ErrorBoundary>
			) }
			{ creating && (
				<CreateFlow
					client={ client }
					onClose={ () => setCreating( false ) }
					onCreated={ ( flow ) =>
						navigate( { view: 'flow', id: flow.id } )
					}
				/>
			) }
		</div>
	);
}

function EmptyState( { onCreate }: { onCreate: () => void } ) {
	return (
		<div className="webhook-craft-empty">
			<h2>{ __( 'No flows yet', 'webhook-craft' ) }</h2>
			<p>
				{ __(
					'A flow watches for an event on this site (the trigger), builds a JSON payload from it, and sends it to a web address you choose. New flows start disabled and send nothing until you publish and enable them.',
					'webhook-craft'
				) }
			</p>
			<Button variant="primary" onClick={ onCreate }>
				{ __( 'Add your first flow', 'webhook-craft' ) }
			</Button>
		</div>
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

function CreateFlow( {
	client,
	onClose,
	onCreated,
}: {
	client: Client;
	onClose: () => void;
	onCreated: ( flow: FlowSummary ) => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const submit = async () => {
		setBusy( true );
		try {
			onCreated( await createFlow( client, name.trim() ) );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
			setBusy( false );
		}
	};

	return (
		<Modal
			className="webhook-craft-modal"
			title={ __( 'Add flow', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					void submit();
				} }
			>
				{ error !== null && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'webhook-craft' ) }
					help={ __(
						'For you and other administrators; it is never sent.',
						'webhook-craft'
					) }
					value={ name }
					maxLength={ 191 }
					onChange={ setName }
				/>
				<div className="webhook-craft-modal-actions">
					<Button
						variant="secondary"
						onClick={ onClose }
						disabled={ busy }
					>
						{ __( 'Cancel', 'webhook-craft' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || name.trim() === '' }
					>
						{ __( 'Create', 'webhook-craft' ) }
					</Button>
				</div>
			</form>
		</Modal>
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
							{ __( 'Trigger', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Sends to', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Last 7 days', 'webhook-craft' ) }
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
							<td>{ triggerLabel( item, triggers ) }</td>
							<td>{ item.destinationHost ?? '—' }</td>
							<td>{ activityLabel( item ) }</td>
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
