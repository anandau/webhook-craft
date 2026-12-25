/**
 * WordPress dependencies
 */
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from './api/client';
import { getCatalog } from './api/flows';
import type { Catalog } from './api/flows';
import type { Boot, Capabilities } from './boot';
import { failureMessage } from './messages';
import { navigate, useRoute } from './router';
import type { Route } from './router';
import { Credentials } from './screens/Credentials';
import { Deliveries } from './screens/Deliveries';
import { DeliveryDetail } from './screens/DeliveryDetail';
import { AddFlow } from './screens/AddFlow';
import { FlowEditor } from './screens/FlowEditor';
import { FlowsList } from './screens/FlowsList';
import { StatusScreen } from './screens/Status';

interface Props {
	boot: Boot;
	client: Client;
}

/**
 * The top-level screen a route belongs to, for the navigation.
 *
 * @param route Route.
 */
function section( route: Route ): Route[ 'view' ] {
	switch ( route.view ) {
		case 'flow':
		case 'new':
			return 'flows';
		case 'delivery':
			return 'deliveries';
		default:
			return route.view;
	}
}

function NavLink( {
	route,
	current,
	label,
}: {
	route: Route;
	current: Route;
	label: string;
} ) {
	const active = route.view === section( current );
	return (
		<a
			href={ `?page=webhook-craft${ route.view === 'flows' ? '' : `&view=${ route.view }` }` }
			className={ `nav-tab${ active ? ' nav-tab-active' : '' }` }
			aria-current={ active ? 'page' : undefined }
			onClick={ ( event ) => {
				event.preventDefault();
				navigate( route );
			} }
		>
			{ label }
		</a>
	);
}

/**
 * Whether the user may see a section; the server checks every request again.
 *
 * @param view Section.
 * @param can  Capabilities.
 */
function allowed( view: Route[ 'view' ], can: Capabilities ): boolean {
	switch ( view ) {
		case 'flows':
		case 'flow':
		case 'new':
			return can.manageFlows;
		case 'deliveries':
		case 'delivery':
			return can.viewLogs;
		case 'credentials':
			return can.manageCredentials;
		default:
			return can.manageSettings;
	}
}

const SECTIONS: ReadonlyArray< Route[ 'view' ] > = [
	'flows',
	'deliveries',
	'credentials',
	'status',
];

export function App( { boot, client }: Props ) {
	const requested = useRoute();
	const can = boot.capabilities;
	const [ catalog, setCatalog ] = useState< Catalog | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	// The AI assistant as the page opened, kept up to date when its switch is saved.
	const [ ai, setAi ] = useState( boot.aiAssistant );
	const assistant =
		ai !== null && ai.state === 'ready' && catalog !== null
			? { catalog, providers: ai.providers }
			: null;

	useEffect( () => {
		if ( ! can.manageFlows ) {
			return undefined;
		}

		let current = true;
		getCatalog( client ).then(
			( result ) => current && setCatalog( result ),
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, can.manageFlows ] );

	// The address may name a screen the user cannot open; the first one they can is shown.
	const first = SECTIONS.find( ( view ) => allowed( view, can ) );
	let route: Route | null = null;
	if ( allowed( requested.view, can ) ) {
		route = requested;
	} else if ( first !== undefined ) {
		route = { view: first } as Route;
	}

	let screen;
	if ( route === null ) {
		screen = (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'You are not allowed to use Webhook Craft.',
					'webhook-craft'
				) }
			</Notice>
		);
	} else if ( route.view === 'status' ) {
		screen = (
			<StatusScreen
				status={ boot.status }
				client={ client }
				onAiChange={ boot.aiAssistant === null ? undefined : setAi }
			/>
		);
	} else if ( route.view === 'deliveries' ) {
		screen = (
			<Deliveries
				key={ `${ route.flow ?? 0 }-${ route.status ?? '' }` }
				client={ client }
				canReadFlows={ can.manageFlows }
				flow={ route.flow }
				status={ route.status }
			/>
		);
	} else if ( route.view === 'delivery' ) {
		screen = (
			<DeliveryDetail
				key={ route.id }
				client={ client }
				id={ route.id }
				canReplay={ can.replay }
				canReadFlows={ can.manageFlows }
				canReveal={ can.viewSensitive }
				triggers={ catalog?.triggers ?? [] }
			/>
		);
	} else if ( route.view === 'credentials' ) {
		screen = <Credentials client={ client } />;
	} else if ( error !== null ) {
		screen = (
			<Notice status="error" isDismissible={ false }>
				{ error }
			</Notice>
		);
	} else if ( catalog === null ) {
		screen = <Spinner />;
	} else if ( route.view === 'flow' ) {
		screen = (
			<FlowEditor
				key={ route.id }
				client={ client }
				catalog={ catalog }
				capabilities={ can }
				id={ route.id }
				openTest={ route.test === true }
				assistant={ assistant }
			/>
		);
	} else if ( route.view === 'new' ) {
		screen = (
			<AddFlow
				key={ route.trigger ?? '' }
				client={ client }
				catalog={ catalog }
				capabilities={ can }
				trigger={ route.trigger }
			/>
		);
	} else {
		screen = (
			<FlowsList
				client={ client }
				triggers={ catalog.triggers }
				assistant={ assistant }
			/>
		);
	}

	const labels: Record< string, string > = {
		flows: __( 'Flows', 'webhook-craft' ),
		deliveries: __( 'Deliveries', 'webhook-craft' ),
		credentials: __( 'Credentials', 'webhook-craft' ),
		status: __( 'Status', 'webhook-craft' ),
	};

	return (
		<div className="webhook-craft-admin">
			<nav
				className="nav-tab-wrapper"
				aria-label={ __( 'Webhook Craft', 'webhook-craft' ) }
			>
				{ route !== null &&
					SECTIONS.filter( ( view ) => allowed( view, can ) ).map(
						( view ) => (
							<NavLink
								key={ view }
								route={ { view } as Route }
								current={ route }
								label={ labels[ view ] ?? view }
							/>
						)
					) }
			</nav>
			{ screen }
		</div>
	);
}
