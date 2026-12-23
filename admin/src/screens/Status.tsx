/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Notice,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { getDiagnostics } from '../api/operations';
import type { OutboundDeliveryStatus, SystemStatus } from '../boot';
import { databaseSchemaLabel, masterKeyLabel, sendGateLabel } from '../labels';
import { failureMessage } from '../messages';
import {
	AgentControls,
	DataControls,
	HealthPanel,
	SendingControls,
} from './Settings';

interface Row {
	label: string;
	value: string;
}

function yesNo( value: boolean ): string {
	return value
		? __( 'Available', 'webhook-craft' )
		: __( 'Not available', 'webhook-craft' );
}

function outboundDeliveryLabel( status: OutboundDeliveryStatus ): string {
	return sendGateLabel( status );
}

export const DIAGNOSTICS_FILE = 'webhook-craft-diagnostics.json';

/**
 * Saves the diagnostics file: health facts and versions to share with support.
 *
 * @param props        Props.
 * @param props.client REST client.
 */
export function DiagnosticsCard( { client }: { client: Client } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const download = () => {
		setBusy( true );
		setError( null );
		getDiagnostics( client ).then(
			( data ) => {
				const url = URL.createObjectURL(
					new Blob( [ JSON.stringify( data, null, 2 ) + '\n' ], {
						type: 'application/json',
					} )
				);
				const link = document.createElement( 'a' );
				link.href = url;
				link.download = DIAGNOSTICS_FILE;
				link.click();
				URL.revokeObjectURL( url );
				setBusy( false );
			},
			( failure ) => {
				setError( failureMessage( failure ) );
				setBusy( false );
			}
		);
	};

	return (
		<Card>
			<CardHeader>
				<h2>{ __( 'Diagnostics', 'webhook-craft' ) }</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'Download the health facts and software versions as a file to share with support. It contains no webhook addresses, customer data, request contents or secrets.',
						'webhook-craft'
					) }
				</p>
				{ error !== null && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ download }
				>
					{ __( 'Download diagnostics', 'webhook-craft' ) }
				</Button>
			</CardBody>
		</Card>
	);
}

/**
 * Settings and status: sending controls, live health and the boot-time system summary. The
 * controls and health need a REST client; without one (tests of the summary alone) only the
 * summary shows.
 *
 * @param props        Props.
 * @param props.status Boot status snapshot.
 * @param props.client REST client.
 */
export function StatusScreen( {
	status,
	client,
}: {
	status: SystemStatus;
	client?: Client;
} ) {
	const rows: Row[] = [
		{
			label: __( 'Plugin version', 'webhook-craft' ),
			value: status.pluginVersion,
		},
		{ label: __( 'PHP', 'webhook-craft' ), value: status.phpVersion },
		{
			label: __( 'WordPress', 'webhook-craft' ),
			value: status.wordpressVersion,
		},
		{
			label: __( 'Environment type', 'webhook-craft' ),
			value: status.environmentType,
		},
		{
			label: __( 'Multisite', 'webhook-craft' ),
			value: status.multisite
				? __( 'Yes', 'webhook-craft' )
				: __( 'No', 'webhook-craft' ),
		},
		{
			label: __( 'WooCommerce (optional)', 'webhook-craft' ),
			value:
				status.woocommerceVersion ??
				__( 'Not active', 'webhook-craft' ),
		},
		{
			label: __( 'Abilities API (optional)', 'webhook-craft' ),
			value: yesNo( status.abilitiesApi ),
		},
		{
			label: __( 'AI Client (optional)', 'webhook-craft' ),
			value: yesNo( status.aiClient ),
		},
		{
			label: __( 'Sodium encryption', 'webhook-craft' ),
			value: yesNo( status.sodium ),
		},
		{
			label: __( 'Master key', 'webhook-craft' ),
			value: masterKeyLabel( status.masterKey ),
		},
		{
			label: __( 'Database schema', 'webhook-craft' ),
			value: databaseSchemaLabel( status.databaseSchema ),
		},
		{
			label: __( 'Outbound delivery', 'webhook-craft' ),
			value: outboundDeliveryLabel( status.outboundDelivery ),
		},
	];

	return (
		<div className="webhook-craft-status">
			<h1>{ __( 'Status', 'webhook-craft' ) }</h1>
			{ client !== undefined && <SendingControls client={ client } /> }
			{ client !== undefined && <HealthPanel client={ client } /> }
			{ client !== undefined && <DataControls client={ client } /> }
			{ client !== undefined && <AgentControls client={ client } /> }
			{ client !== undefined && <DiagnosticsCard client={ client } /> }
			<Card>
				<CardHeader>
					<h2>{ __( 'System', 'webhook-craft' ) }</h2>
				</CardHeader>
				<CardBody>
					<table className="widefat striped">
						<tbody>
							{ rows.map( ( row ) => (
								<tr key={ row.label }>
									<th scope="row">{ row.label }</th>
									<td>{ row.value }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</CardBody>
			</Card>
		</div>
	);
}
