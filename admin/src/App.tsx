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
import type { Boot } from './boot';
import { failureMessage } from './messages';
import { navigate, useRoute } from './router';
import type { Route } from './router';
import { FlowEditor } from './screens/FlowEditor';
import { FlowsList } from './screens/FlowsList';
import { StatusScreen } from './screens/Status';

interface Props {
	boot: Boot;
	client: Client;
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
	const active =
		route.view === current.view ||
		( route.view === 'flows' && current.view === 'flow' );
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

export function App( { boot, client }: Props ) {
	const route = useRoute();
	const can = boot.capabilities;
	const [ catalog, setCatalog ] = useState< Catalog | null >( null );
	const [ error, setError ] = useState< string | null >( null );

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

	const showStatus =
		can.manageSettings && ( route.view === 'status' || ! can.manageFlows );

	let screen;
	if ( showStatus ) {
		screen = <StatusScreen status={ boot.status } />;
	} else if ( ! can.manageFlows ) {
		screen = (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'You are not allowed to manage flows.',
					'webhook-craft'
				) }
			</Notice>
		);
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
			/>
		);
	} else {
		screen = <FlowsList client={ client } triggers={ catalog.triggers } />;
	}

	return (
		<div className="webhook-craft-admin">
			<nav
				className="nav-tab-wrapper"
				aria-label={ __( 'Webhook Craft', 'webhook-craft' ) }
			>
				{ can.manageFlows && (
					<NavLink
						route={ { view: 'flows' } }
						current={ route }
						label={ __( 'Flows', 'webhook-craft' ) }
					/>
				) }
				{ can.manageSettings && (
					<NavLink
						route={ { view: 'status' } }
						current={ route }
						label={ __( 'Status', 'webhook-craft' ) }
					/>
				) }
			</nav>
			{ screen }
		</div>
	);
}
