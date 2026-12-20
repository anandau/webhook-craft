/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Modal,
	Notice,
	RadioControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { ApiError } from '../api/client';
import { getHealth, getSettings, updateSettings } from '../api/operations';
import type { Health, Settings, SettingsChange } from '../api/operations';
import {
	databaseSchemaLabel,
	masterKeyLabel,
	sendGateLabel,
	timeLabel,
} from '../labels';
import { failureMessage } from '../messages';

/**
 * An action that lets held deliveries go: lifting the pause, acknowledging the resume hold
 * after a reactivation, or recording the site's current address (D36; ADR-0020).
 */
type Release = 'resume' | 'acknowledge' | 'origin';

function releaseChange( release: Release ): SettingsChange {
	switch ( release ) {
		case 'resume':
			return { paused: false };
		case 'acknowledge':
			return { acknowledgeResume: true };
		default:
			return { recordOrigin: true };
	}
}

function releaseTitle( release: Release ): string {
	switch ( release ) {
		case 'resume':
			return __( 'Resume sending?', 'webhook-craft' );
		case 'acknowledge':
			return __( 'Resume after reactivation?', 'webhook-craft' );
		default:
			return __( 'Record this site address?', 'webhook-craft' );
	}
}

/**
 * The global pause, the resume acknowledgement and the recorded origin. Releasing held work
 * while deliveries wait asks whether to send or cancel them; nothing is cancelled otherwise.
 *
 * @param props        Props.
 * @param props.client REST client.
 */
export function SendingControls( { client }: { client: Client } ) {
	const [ settings, setSettings ] = useState< Settings | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ release, setRelease ] = useState< Release | null >( null );
	const [ reload, setReload ] = useState( 0 );

	useEffect( () => {
		let current = true;
		getSettings( client ).then(
			( result ) => {
				if ( current ) {
					setSettings( result );
				}
			},
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, reload ] );

	const apply = useCallback(
		async ( change: SettingsChange, done: string ) => {
			setBusy( true );
			setError( null );
			setNotice( null );
			try {
				setSettings( await updateSettings( client, change ) );
				setNotice( done );
				setRelease( null );
			} catch ( failure ) {
				setError( failureMessage( failure ) );
				if (
					failure instanceof ApiError &&
					failure.code === 'webhook_craft_waiting_choice_required'
				) {
					// Deliveries started waiting since the screen was read: read the count again
					// and keep the dialog open for the choice.
					setReload( ( value ) => value + 1 );
				} else {
					setRelease( null );
				}
			}
			setBusy( false );
		},
		[ client ]
	);

	if ( settings === null ) {
		return (
			<Card>
				<CardHeader>
					<h2>{ __( 'Sending', 'webhook-craft' ) }</h2>
				</CardHeader>
				<CardBody>
					{ error === null ? (
						<Spinner />
					) : (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
				</CardBody>
			</Card>
		);
	}

	const originNeeded =
		settings.origin.recorded === null || ! settings.origin.matches;

	return (
		<Card className="webhook-craft-sending">
			<CardHeader>
				<h2>{ __( 'Sending', 'webhook-craft' ) }</h2>
			</CardHeader>
			<CardBody>
				{ error !== null && (
					<Notice status="error" onRemove={ () => setError( null ) }>
						{ error }
					</Notice>
				) }
				{ notice !== null && (
					<Notice
						status="success"
						onRemove={ () => setNotice( null ) }
					>
						{ notice }
					</Notice>
				) }
				<table className="widefat striped webhook-craft-facts">
					<tbody>
						<tr>
							<th scope="row">
								{ __( 'Outbound delivery', 'webhook-craft' ) }
							</th>
							<td>{ sendGateLabel( settings.sendGate ) }</td>
						</tr>
						<tr>
							<th scope="row">
								{ __( 'Waiting deliveries', 'webhook-craft' ) }
							</th>
							<td>
								{ settings.waiting === null
									? __( 'Unknown', 'webhook-craft' )
									: settings.waiting }
							</td>
						</tr>
						<tr>
							<th scope="row">
								{ __(
									'Recorded site address',
									'webhook-craft'
								) }
							</th>
							<td>
								{ settings.origin.recorded === null &&
									__( 'Not recorded', 'webhook-craft' ) }
								{ settings.origin.recorded !== null &&
									settings.origin.matches &&
									settings.origin.recorded }
								{ settings.origin.recorded !== null &&
									! settings.origin.matches &&
									sprintf(
										/* translators: 1: the recorded address, 2: the site's current address. */
										__(
											'%1$s (this site is now %2$s)',
											'webhook-craft'
										),
										settings.origin.recorded,
										settings.origin.current
									) }
							</td>
						</tr>
					</tbody>
				</table>
				<div className="webhook-craft-sending-actions">
					{ settings.paused ? (
						<Button
							variant="primary"
							disabled={ busy }
							onClick={ () => setRelease( 'resume' ) }
						>
							{ __( 'Resume sending…', 'webhook-craft' ) }
						</Button>
					) : (
						<Button
							variant="secondary"
							isBusy={ busy }
							disabled={ busy }
							onClick={ () =>
								void apply(
									{ paused: true },
									__(
										'Sending paused. Deliveries wait until you resume; none is cancelled.',
										'webhook-craft'
									)
								)
							}
						>
							{ __( 'Pause sending', 'webhook-craft' ) }
						</Button>
					) }
					{ settings.resumeRequired && (
						<Button
							variant="primary"
							disabled={ busy }
							onClick={ () => setRelease( 'acknowledge' ) }
						>
							{ __(
								'Resume after reactivation…',
								'webhook-craft'
							) }
						</Button>
					) }
					{ originNeeded && settings.origin.current !== '' && (
						<Button
							variant="secondary"
							disabled={ busy }
							onClick={ () => setRelease( 'origin' ) }
						>
							{ __(
								'Record this site address…',
								'webhook-craft'
							) }
						</Button>
					) }
				</div>
				<p className="description">
					{ __(
						'Pausing holds every delivery, including retries and test sends. Nothing is lost; resuming asks what to do with the deliveries that waited.',
						'webhook-craft'
					) }
				</p>
			</CardBody>
			{ release !== null && (
				<ReleaseDialog
					release={ release }
					settings={ settings }
					busy={ busy }
					onClose={ () => setRelease( null ) }
					onConfirm={ ( waiting ) =>
						void apply(
							waiting === undefined
								? releaseChange( release )
								: { ...releaseChange( release ), waiting },
							waiting === 'cancel'
								? __(
										'Done. The waiting deliveries were cancelled.',
										'webhook-craft'
									)
								: __( 'Done.', 'webhook-craft' )
						)
					}
				/>
			) }
		</Card>
	);
}

/**
 * Confirms a release. With deliveries waiting (or an unknown count) the administrator chooses
 * to send or cancel them; with none it is a plain confirmation.
 *
 * @param props           Props.
 * @param props.release   What is released.
 * @param props.settings  Current settings.
 * @param props.busy      Whether a change is being saved.
 * @param props.onClose   Closes without a change.
 * @param props.onConfirm Applies the release with the choice for waiting deliveries.
 */
function ReleaseDialog( {
	release,
	settings,
	busy,
	onClose,
	onConfirm,
}: {
	release: Release;
	settings: Settings;
	busy: boolean;
	onClose: () => void;
	onConfirm: ( waiting?: 'send' | 'cancel' ) => void;
} ) {
	const [ choice, setChoice ] = useState< 'send' | 'cancel' | '' >( '' );
	const ask = settings.waiting === null || settings.waiting > 0;

	return (
		<Modal title={ releaseTitle( release ) } onRequestClose={ onClose }>
			{ release === 'origin' && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: the site's current address. */
						__(
							'Record %s only if this is the live site. If it is a copy (staging, a clone or a backup restore), do not record it: its flows would send real requests to the receivers of the live site.',
							'webhook-craft'
						),
						settings.origin.current
					) }
				</Notice>
			) }
			{ release === 'acknowledge' && (
				<p>
					{ __(
						'Deliveries were waiting when the plugin was reactivated. Resuming lets sending continue.',
						'webhook-craft'
					) }
				</p>
			) }
			{ ask ? (
				<RadioControl
					label={
						settings.waiting === null
							? __(
									'Deliveries may be waiting. What should happen to them?',
									'webhook-craft'
								)
							: sprintf(
									/* translators: %d: number of deliveries. */
									_n(
										'%d delivery is waiting. What should happen to it?',
										'%d deliveries are waiting. What should happen to them?',
										settings.waiting,
										'webhook-craft'
									),
									settings.waiting
								)
					}
					selected={ choice }
					options={ [
						{
							value: 'send',
							label: __(
								'Send them as their turn comes',
								'webhook-craft'
							),
						},
						{
							value: 'cancel',
							label: __(
								'Cancel them (they are not sent; this cannot be undone)',
								'webhook-craft'
							),
						},
					] }
					onChange={ ( value: string ) =>
						setChoice(
							value === 'send' || value === 'cancel' ? value : ''
						)
					}
				/>
			) : (
				<p>{ __( 'No deliveries are waiting.', 'webhook-craft' ) }</p>
			) }
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Cancel', 'webhook-craft' ) }
				</Button>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy || ( ask && choice === '' ) }
					accessibleWhenDisabled
					onClick={ () =>
						onConfirm( choice === '' ? undefined : choice )
					}
				>
					{ __( 'Confirm', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

function yes( value: boolean ): string {
	return value ? __( 'Yes', 'webhook-craft' ) : __( 'No', 'webhook-craft' );
}

/**
 * Live health from `/health`: codes, counts and times only (ADR-0020).
 *
 * @param props        Props.
 * @param props.client REST client.
 */
/**
 * WooCommerce's state for the order triggers (ADR-0025), in words.
 *
 * @param woocommerce             Reported state.
 * @param woocommerce.version     Active version, or null.
 * @param woocommerce.unavailable Why the order triggers are unavailable, or null.
 */
function woocommerceLabel( woocommerce: {
	version: string | null;
	unavailable: string | null;
} ): string {
	if ( woocommerce.unavailable === 'webhook_craft_woocommerce_missing' ) {
		return __(
			'Not active: order triggers are unavailable',
			'webhook-craft'
		);
	}
	if ( woocommerce.unavailable !== null ) {
		return sprintf(
			/* translators: %s: WooCommerce version. */
			__(
				'Version %s is older than 9.0: order triggers are unavailable',
				'webhook-craft'
			),
			woocommerce.version ?? '?'
		);
	}
	return sprintf(
		/* translators: %s: WooCommerce version. */
		__( 'Active (%s): order triggers are available', 'webhook-craft' ),
		woocommerce.version ?? '?'
	);
}

/**
 * Whether `phone.normalize` can run on this server (D57), in words.
 *
 * @param available Reported availability; null when not reported.
 * @param unknown   The label for an unknown part.
 */
function phoneLabel( available: boolean | null, unknown: string ): string {
	if ( available === null ) {
		return unknown;
	}
	return available
		? __( 'Available', 'webhook-craft' )
		: __(
				'Not available: PHP on this server has neither the mbstring nor the iconv extension, so flows that normalize phone numbers fail',
				'webhook-craft'
			);
}

export function HealthPanel( { client }: { client: Client } ) {
	const [ health, setHealth ] = useState< Health | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ reload, setReload ] = useState( 0 );

	useEffect( () => {
		let current = true;
		getHealth( client ).then(
			( result ) => {
				if ( current ) {
					setHealth( result );
					setError( null );
				}
			},
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, reload ] );

	const unknown = __( 'Unknown', 'webhook-craft' );
	const rows: Array< [ string, string ] > =
		health === null
			? []
			: [
					[
						__( 'Database schema', 'webhook-craft' ),
						health.schema === null
							? unknown
							: databaseSchemaLabel( health.schema ),
					],
					[
						__( 'Master key', 'webhook-craft' ),
						masterKeyLabel( health.masterKey.current ),
					],
					[
						__( 'Previous master key', 'webhook-craft' ),
						health.masterKey.previous === 'missing'
							? __(
									'None (no rotation in progress)',
									'webhook-craft'
								)
							: masterKeyLabel( health.masterKey.previous ),
					],
					[
						__( 'Awaiting re-encryption', 'webhook-craft' ),
						health.reencryption === null
							? unknown
							: String( health.reencryption ),
					],
					[
						__( 'Outbound delivery', 'webhook-craft' ),
						sendGateLabel( health.sendGate ),
					],
					[
						__( 'Waiting deliveries', 'webhook-craft' ),
						health.queue.waiting === null
							? unknown
							: String( health.queue.waiting ),
					],
					[
						__( 'Oldest waiting since', 'webhook-craft' ),
						timeLabel( health.queue.oldestWaitingAt ),
					],
					[
						__( 'Action Scheduler', 'webhook-craft' ),
						health.scheduler.available
							? __( 'Available', 'webhook-craft' )
							: __(
									'Not available (deliveries are not processed)',
									'webhook-craft'
								),
					],
					[
						__( 'Watchdog scheduled', 'webhook-craft' ),
						health.scheduler.watchdogScheduled === null
							? unknown
							: yes( health.scheduler.watchdogScheduled ),
					],
					[
						__( 'WP-Cron disabled', 'webhook-craft' ),
						health.scheduler.wpCronDisabled
							? __(
									'Yes (a server cron job must run WP-Cron)',
									'webhook-craft'
								)
							: __( 'No', 'webhook-craft' ),
					],
					[
						__( 'Failed event captures', 'webhook-craft' ),
						health.dispatch.failures === 0
							? __( 'None', 'webhook-craft' )
							: sprintf(
									/* translators: 1: number of failures, 2: error code, 3: time. */
									__(
										'%1$d (last: %2$s, %3$s)',
										'webhook-craft'
									),
									health.dispatch.failures,
									health.dispatch.lastCode ?? unknown,
									timeLabel( health.dispatch.lastAt )
								),
					],
					[
						__( 'Phone formatting', 'webhook-craft' ),
						phoneLabel( health.phoneFormatting, unknown ),
					],
					[
						__( 'WooCommerce', 'webhook-craft' ),
						woocommerceLabel( health.woocommerce ),
					],
					[
						__( 'Environment type', 'webhook-craft' ),
						health.environment,
					],
				];

	return (
		<Card className="webhook-craft-health">
			<CardHeader>
				<h2>{ __( 'Health', 'webhook-craft' ) }</h2>
				<Button
					variant="secondary"
					onClick={ () => setReload( ( value ) => value + 1 ) }
				>
					{ __( 'Check again', 'webhook-craft' ) }
				</Button>
			</CardHeader>
			<CardBody>
				{ error !== null && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ health === null && error === null && <Spinner /> }
				{ rows.length > 0 && (
					<table className="widefat striped webhook-craft-facts">
						<tbody>
							{ rows.map( ( [ label, value ] ) => (
								<tr key={ label }>
									<th scope="row">{ label }</th>
									<td>{ value }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</CardBody>
		</Card>
	);
}
