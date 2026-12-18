/**
 * WordPress dependencies
 */
import { Card, CardBody, CardHeader, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type {
	DatabaseSchemaStatus,
	MasterKeyStatus,
	OutboundDeliveryStatus,
	SystemStatus,
} from './boot';

interface Row {
	label: string;
	value: string;
}

function yesNo( value: boolean ): string {
	return value
		? __( 'Available', 'webhook-craft' )
		: __( 'Not available', 'webhook-craft' );
}

function masterKeyLabel( status: MasterKeyStatus ): string {
	switch ( status ) {
		case 'ready':
			return __( 'Configured', 'webhook-craft' );
		case 'missing':
			return __( 'Not configured', 'webhook-craft' );
		case 'malformed':
			return __(
				'Configured but invalid (expected 32 bytes, base64)',
				'webhook-craft'
			);
		default:
			return __( 'Unknown', 'webhook-craft' );
	}
}

function databaseSchemaLabel( status: DatabaseSchemaStatus ): string {
	switch ( status ) {
		case 'current':
			return __( 'Up to date', 'webhook-craft' );
		case 'pending':
			return __(
				'Update pending (delivery stays off until it completes)',
				'webhook-craft'
			);
		case 'newer':
			return __(
				'Newer than this plugin version (delivery stays off)',
				'webhook-craft'
			);
		default:
			return __( 'Unknown', 'webhook-craft' );
	}
}

function outboundDeliveryLabel( status: OutboundDeliveryStatus ): string {
	switch ( status ) {
		case 'allowed':
			return __( 'On', 'webhook-craft' );
		case 'webhook_craft_not_production':
			return __(
				'Held: the environment type is not production',
				'webhook-craft'
			);
		case 'webhook_craft_outbound_disabled':
			return __(
				'Held: WEBHOOK_CRAFT_OUTBOUND_ENABLED is not set to true',
				'webhook-craft'
			);
		case 'webhook_craft_origin_unrecorded':
			return __(
				'Held: the site origin is not recorded yet',
				'webhook-craft'
			);
		case 'webhook_craft_origin_mismatch':
			return __(
				'Held: the site address changed since the origin was recorded (a clone or a move)',
				'webhook-craft'
			);
		case 'webhook_craft_resume_required':
			return __(
				'Held: deliveries were waiting when the plugin was reactivated; resuming needs an acknowledgement',
				'webhook-craft'
			);
		case 'webhook_craft_curl_unavailable':
			return __(
				'Held: WordPress cannot send with cURL, so the destination address cannot be pinned',
				'webhook-craft'
			);
		case 'webhook_craft_proxy_configured':
			return __( 'Held: an HTTP proxy is configured', 'webhook-craft' );
		case 'webhook_craft_schema_not_current':
			return __(
				'Off until the database schema is up to date',
				'webhook-craft'
			);
		default:
			return __( 'Unknown', 'webhook-craft' );
	}
}

export function App( { status }: { status: SystemStatus } ) {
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
		<div className="webhook-craft-admin">
			<h1>{ __( 'Webhook Craft', 'webhook-craft' ) }</h1>
			<Notice status="info" isDismissible={ false }>
				{ __(
					'This is a development build. Flows and credentials cannot be managed here yet. Webhooks are sent only when outbound delivery below is On.',
					'webhook-craft'
				) }
			</Notice>
			<Card>
				<CardHeader>
					<h2>{ __( 'System health', 'webhook-craft' ) }</h2>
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
