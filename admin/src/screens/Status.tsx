/**
 * WordPress dependencies
 */
import { Card, CardBody, CardHeader } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import type { OutboundDeliveryStatus, SystemStatus } from '../boot';
import { databaseSchemaLabel, masterKeyLabel, sendGateLabel } from '../labels';
import { DataControls, HealthPanel, SendingControls } from './Settings';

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
