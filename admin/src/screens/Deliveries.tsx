/**
 * WordPress dependencies
 */
import { Button, Notice, Spinner } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import type { Action, Field, View } from '@wordpress/dataviews/wp';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { DELIVERY_STATES, listDeliveries } from '../api/deliveries';
import type {
	DeliveryPage,
	DeliveryQuery,
	DeliverySummary,
} from '../api/deliveries';
import { listFlows } from '../api/flows';
import { ErrorBoundary } from '../components/ErrorBoundary';
import { deliveryStateLabel, resultLabel, timeLabel } from '../labels';
import { failureMessage } from '../messages';
import { navigate } from '../router';

const PER_PAGE = 20;

interface Props {
	client: Client;
	/** Whether the user may read flows, to show their names and filter by them. */
	canReadFlows: boolean;
	/** A flow to show the deliveries of, from the address. */
	flow?: number | undefined;
	/** A state to show the deliveries in, from the address. */
	status?: string | undefined;
}

export function initialView( flow?: number, status?: string ): View {
	const filters: View[ 'filters' ] = [];
	if ( flow !== undefined ) {
		filters.push( {
			field: 'flow',
			operator: 'is',
			value: String( flow ),
		} );
	}
	if ( status !== undefined ) {
		filters.push( { field: 'status', operator: 'is', value: status } );
	}

	return {
		type: 'table',
		page: 1,
		perPage: PER_PAGE,
		filters,
		fields: [ 'status', 'flow', 'kind', 'attempts', 'result', 'created' ],
		titleField: 'id',
	};
}

/**
 * The history query a view asks for. The server pages and filters, newest first.
 *
 * @param view View.
 */
export function deliveryQueryOf( view: View ): DeliveryQuery {
	const query: DeliveryQuery = {
		page: view.page ?? 1,
		perPage: view.perPage ?? PER_PAGE,
	};
	for ( const filter of view.filters ?? [] ) {
		const value = typeof filter.value === 'string' ? filter.value : '';
		if (
			filter.field === 'status' &&
			( DELIVERY_STATES as readonly string[] ).includes( value )
		) {
			query.status = value;
		}
		if (
			filter.field === 'kind' &&
			( value === 'live' || value === 'test' )
		) {
			query.kind = value;
		}
		if ( filter.field === 'flow' && /^[1-9][0-9]{0,15}$/.test( value ) ) {
			query.flowId = Number( value );
		}
	}

	return query;
}

function kindLabel( item: DeliverySummary ): string {
	if ( item.isTest ) {
		return __( 'Test', 'webhook-craft' );
	}

	return item.parentId === null
		? __( 'Live', 'webhook-craft' )
		: sprintf(
				/* translators: %d: ID of the delivery that was replayed. */
				__( 'Replay of #%d', 'webhook-craft' ),
				item.parentId
			);
}

function attemptsLabel( item: DeliverySummary ): string {
	return sprintf(
		/* translators: 1: attempts made, 2: attempts allowed. */
		__( '%1$d of %2$d', 'webhook-craft' ),
		item.attemptCount,
		item.maxAttempts
	);
}

function flowLabel(
	item: DeliverySummary,
	names: ReadonlyMap< number, string >
): string {
	if ( item.flowId === null ) {
		return __( 'Deleted flow', 'webhook-craft' );
	}

	return (
		names.get( item.flowId ) ??
		sprintf(
			/* translators: %d: flow ID. */
			__( 'Flow #%d', 'webhook-craft' ),
			item.flowId
		)
	);
}

/**
 * Delivery history (ARCHITECTURE.md §14.3; ADR-0021): newest first, filtered by state, flow and
 * live or test. Rows hold identifiers, states, codes and times only.
 *
 * @param props              Props.
 * @param props.client
 * @param props.canReadFlows
 * @param props.flow
 * @param props.status
 */
export function Deliveries( { client, canReadFlows, flow, status }: Props ) {
	const [ view, setView ] = useState< View >( () =>
		initialView( flow, status )
	);
	const [ page, setPage ] = useState< DeliveryPage | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ reload, setReload ] = useState( 0 );
	const [ names, setNames ] = useState< ReadonlyMap< number, string > >(
		new Map()
	);

	const query = useMemo( () => deliveryQueryOf( view ), [ view ] );

	useEffect( () => {
		if ( ! canReadFlows ) {
			return undefined;
		}

		let current = true;
		// Names for the flow column and filter: the 100 most recently updated flows. A flow
		// beyond them is shown by its ID.
		listFlows( client, { page: 1, perPage: 100, orderby: 'updated' } ).then(
			( result ) =>
				current &&
				setNames(
					new Map(
						result.items.map( ( item ) => [ item.id, item.name ] )
					)
				),
			() => undefined
		);
		return () => {
			current = false;
		};
	}, [ client, canReadFlows ] );

	useEffect( () => {
		let current = true;
		setLoading( true );
		listDeliveries( client, query ).then(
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

	const fields: Array< Field< DeliverySummary > > = useMemo(
		() => [
			{
				id: 'id',
				label: __( 'Delivery', 'webhook-craft' ),
				enableHiding: false,
				enableSorting: false,
				getValue: ( { item } ) => item.id,
				render: ( { item } ) => (
					<Button
						variant="link"
						onClick={ () =>
							navigate( { view: 'delivery', id: item.id } )
						}
					>
						{ sprintf(
							/* translators: %d: delivery ID. */
							__( 'Delivery #%d', 'webhook-craft' ),
							item.id
						) }
					</Button>
				),
			},
			{
				id: 'status',
				label: __( 'State', 'webhook-craft' ),
				enableSorting: false,
				elements: DELIVERY_STATES.map( ( state ) => ( {
					value: state,
					label: deliveryStateLabel( state ),
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => item.status,
				render: ( { item } ) => (
					<span>{ deliveryStateLabel( item.status ) }</span>
				),
			},
			{
				id: 'flow',
				label: __( 'Flow', 'webhook-craft' ),
				enableSorting: false,
				elements: [ ...names ].map( ( [ id, name ] ) => ( {
					value: String( id ),
					label: name,
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) =>
					item.flowId === null ? '' : String( item.flowId ),
				render: ( { item } ) => (
					<span>{ flowLabel( item, names ) }</span>
				),
			},
			{
				id: 'kind',
				label: __( 'Kind', 'webhook-craft' ),
				enableSorting: false,
				elements: [
					{ value: 'live', label: __( 'Live', 'webhook-craft' ) },
					{ value: 'test', label: __( 'Test', 'webhook-craft' ) },
				],
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => ( item.isTest ? 'test' : 'live' ),
				render: ( { item } ) => <span>{ kindLabel( item ) }</span>,
			},
			{
				id: 'attempts',
				label: __( 'Attempts', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => attemptsLabel( item ),
			},
			{
				id: 'result',
				label: __( 'Last result', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					resultLabel( item.lastHttpStatus, item.lastErrorCode ),
			},
			{
				id: 'created',
				label: __( 'Created', 'webhook-craft' ),
				enableSorting: false,
				getValue: ( { item } ) => timeLabel( item.createdAt ),
			},
		],
		[ names ]
	);

	const actions: Array< Action< DeliverySummary > > = useMemo(
		() => [
			{
				id: 'view',
				label: __( 'View details', 'webhook-craft' ),
				isPrimary: true,
				callback: ( [ item ] ) => {
					if ( item !== undefined ) {
						navigate( { view: 'delivery', id: item.id } );
					}
				},
			},
		],
		[]
	);

	const items = page?.items ?? [];
	const filtered =
		query.status !== undefined ||
		query.kind !== undefined ||
		query.flowId !== undefined;

	return (
		<div className="webhook-craft-deliveries">
			<div className="webhook-craft-screen-header">
				<h1>{ __( 'Deliveries', 'webhook-craft' ) }</h1>
				<Button
					variant="secondary"
					onClick={ () => setReload( ( value ) => value + 1 ) }
					disabled={ loading }
				>
					{ __( 'Refresh', 'webhook-craft' ) }
				</Button>
			</div>
			<p className="description">
				{ __(
					'Newest first. Bodies, header values and full addresses are never shown here.',
					'webhook-craft'
				) }
			</p>
			{ error !== null && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ ! loading && page !== null && page.total === 0 && ! filtered ? (
				<div className="webhook-craft-empty">
					<p>
						{ __(
							'No deliveries yet. An enabled flow creates one for each event that passes its conditions; a test send creates one too.',
							'webhook-craft'
						) }
					</p>
				</div>
			) : (
				<ErrorBoundary
					fallback={
						<DeliveriesTable
							items={ items }
							names={ names }
							loading={ loading }
							page={ query.page }
							totalPages={ page?.totalPages ?? 1 }
							onPage={ ( next ) =>
								setView( { ...view, page: next } )
							}
						/>
					}
				>
					<DataViews< DeliverySummary >
						data={ items }
						fields={ fields }
						view={ view }
						onChangeView={ ( next ) => setView( next ) }
						search={ false }
						actions={ actions }
						isLoading={ loading }
						getItemId={ ( item ) => String( item.id ) }
						paginationInfo={ {
							totalItems: page?.total ?? 0,
							totalPages: page?.totalPages ?? 1,
						} }
						defaultLayouts={ { table: {} } }
					/>
				</ErrorBoundary>
			) }
		</div>
	);
}

/**
 * The history without DataViews: the same rows and paging (ADR-0022 §5).
 *
 * @param props            Props.
 * @param props.items      Deliveries on the page.
 * @param props.names      Flow names by ID.
 * @param props.loading    Whether a page is loading.
 * @param props.page       Current page.
 * @param props.totalPages Pages.
 * @param props.onPage     Moves to a page.
 */
export function DeliveriesTable( {
	items,
	names,
	loading,
	page,
	totalPages,
	onPage,
}: {
	items: readonly DeliverySummary[];
	names: ReadonlyMap< number, string >;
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
						<th scope="col">
							{ __( 'Delivery', 'webhook-craft' ) }
						</th>
						<th scope="col">{ __( 'State', 'webhook-craft' ) }</th>
						<th scope="col">{ __( 'Flow', 'webhook-craft' ) }</th>
						<th scope="col">{ __( 'Kind', 'webhook-craft' ) }</th>
						<th scope="col">
							{ __( 'Attempts', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Last result', 'webhook-craft' ) }
						</th>
						<th scope="col">
							{ __( 'Created', 'webhook-craft' ) }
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
											view: 'delivery',
											id: item.id,
										} )
									}
								>
									{ sprintf(
										/* translators: %d: delivery ID. */
										__( 'Delivery #%d', 'webhook-craft' ),
										item.id
									) }
								</Button>
							</td>
							<td>{ deliveryStateLabel( item.status ) }</td>
							<td>{ flowLabel( item, names ) }</td>
							<td>{ kindLabel( item ) }</td>
							<td>{ attemptsLabel( item ) }</td>
							<td>
								{ resultLabel(
									item.lastHttpStatus,
									item.lastErrorCode
								) }
							</td>
							<td>{ timeLabel( item.createdAt ) }</td>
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
