/**
 * WordPress dependencies
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Modal,
	Notice,
	RadioControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { FocusableButton } from '../components/FocusableButton';
import type { Client } from '../api/client';
import { ApiError } from '../api/client';
import {
	RETENTION_DAYS,
	getHealth,
	getSettings,
	updateSettings,
} from '../api/operations';
import type {
	AgentSwitch,
	AgentSwitches,
	AiAssistant,
	AiState,
	Health,
	Settings,
	SettingsChange,
} from '../api/operations';
import {
	databaseSchemaLabel,
	masterKeyLabel,
	sendGateLabel,
	timeLabel,
} from '../labels';
import { failureMessage } from '../messages';
import { navigate } from '../router';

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
		<Modal
			className="webhook-craft-modal"
			title={ releaseTitle( release ) }
			onRequestClose={ onClose }
		>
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
				<FocusableButton
					variant="primary"
					isBusy={ busy }
					disabled={ busy || ( ask && choice === '' ) }
					onClick={ () =>
						onConfirm( choice === '' ? undefined : choice )
					}
				>
					{ __( 'Confirm', 'webhook-craft' ) }
				</FocusableButton>
			</div>
		</Modal>
	);
}

/**
 * How long finished deliveries are kept, and whether uninstalling deletes the plugin's data
 * (D67; ADR-0027). Saving changes local settings only and never sends a request.
 *
 * @param props        Props.
 * @param props.client REST client.
 */
export function DataControls( { client }: { client: Client } ) {
	const [ settings, setSettings ] = useState< Settings | null >( null );
	const [ days, setDays ] = useState( '' );
	const [ remove, setRemove ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );

	const show = useCallback( ( result: Settings ) => {
		setSettings( result );
		setDays( String( result.retentionDays ) );
		setRemove( result.deleteDataOnUninstall );
	}, [] );

	useEffect( () => {
		let current = true;
		getSettings( client ).then(
			( result ) => current && show( result ),
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, show ] );

	const parsed = /^[0-9]{1,2}$/.test( days.trim() )
		? Number( days.trim() )
		: null;
	const valid =
		parsed !== null &&
		parsed >= RETENTION_DAYS.min &&
		parsed <= RETENTION_DAYS.max;
	const changed =
		settings !== null &&
		( parsed !== settings.retentionDays ||
			remove !== settings.deleteDataOnUninstall );

	const save = async () => {
		if ( settings === null || ! valid || parsed === null ) {
			return;
		}
		setBusy( true );
		setError( null );
		setNotice( null );
		try {
			show(
				await updateSettings( client, {
					retentionDays: parsed,
					deleteDataOnUninstall: remove,
				} )
			);
			setNotice( __( 'Data settings saved.', 'webhook-craft' ) );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
		}
		setBusy( false );
	};

	return (
		<Card className="webhook-craft-data">
			<CardHeader>
				<h2>{ __( 'Data', 'webhook-craft' ) }</h2>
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
				{ settings === null && error === null && <Spinner /> }
				{ settings !== null && (
					<>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							type="number"
							min={ RETENTION_DAYS.min }
							max={ RETENTION_DAYS.max }
							label={ __(
								'Keep finished deliveries for (days)',
								'webhook-craft'
							) }
							help={ sprintf(
								/* translators: 1: fewest days, 2: most days. */
								__(
									'From %1$d to %2$d days. Older finished deliveries are deleted with their attempts, together with their replays. A purged delivery can no longer be viewed or replayed, and an event that happens again after its delivery was purged is no longer recognised as a duplicate. Deliveries still waiting after 7 days are cancelled.',
									'webhook-craft'
								),
								RETENTION_DAYS.min,
								RETENTION_DAYS.max
							) }
							value={ days }
							onChange={ setDays }
						/>
						{ ! valid && (
							<p
								className="webhook-craft-field-error"
								role="alert"
							>
								{ sprintf(
									/* translators: 1: fewest days, 2: most days. */
									__(
										'Enter a whole number of days from %1$d to %2$d.',
										'webhook-craft'
									),
									RETENTION_DAYS.min,
									RETENTION_DAYS.max
								) }
							</p>
						) }
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Delete all Webhook Craft data when the plugin is uninstalled',
								'webhook-craft'
							) }
							help={ __(
								'Off by default: uninstalling keeps flows, credentials, deliveries and settings, so a reinstall continues where it stopped. When on, deleting the plugin removes its tables, settings, capabilities and scheduled jobs on this site. Deactivating never deletes anything.',
								'webhook-craft'
							) }
							checked={ remove }
							onChange={ setRemove }
						/>
						<div className="webhook-craft-data-actions">
							<FocusableButton
								variant="primary"
								isBusy={ busy }
								disabled={ busy || ! valid || ! changed }
								onClick={ save }
							>
								{ __( 'Save data settings', 'webhook-craft' ) }
							</FocusableButton>
						</div>
					</>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Deliveries cancelled after waiting 7 days that are still kept, in words.
 *
 * @param retention Retention health.
 * @param unknown   Text for a count that could not be read.
 */
function expiredLabel(
	retention: Health[ 'retention' ],
	unknown: string
): string {
	if ( retention.waitingExpired === null ) {
		return unknown;
	}
	if ( retention.waitingExpired === 0 ) {
		return sprintf(
			/* translators: %d: number of days. */
			__( 'None in the last %d days', 'webhook-craft' ),
			retention.days
		);
	}
	return sprintf(
		/* translators: 1: number of deliveries, 2: number of days, 3: time. */
		__(
			'%1$d cancelled after waiting 7 days, in the last %2$d days (last: %3$s)',
			'webhook-craft'
		),
		retention.waitingExpired,
		retention.days,
		timeLabel( retention.lastExpiredAt )
	);
}

/**
 * What each agent switch turns on, in words.
 */
function agentSwitchText(): Record<
	AgentSwitch,
	{ label: string; help: string }
> {
	return {
		discovery: {
			label: __(
				'Discovery and synthetic preview tools',
				'webhook-craft'
			),
			help: __(
				'Off by default. When on, users who can manage flows can let an agent list triggers, fields and transformers, check a flow definition, run a transformer chain on a value they supply, and preview a flow with the plugin’s made-up samples. These tools read no orders, posts, users or comments, and save nothing.',
				'webhook-craft'
			),
		},
		read: {
			label: __( 'Read flows', 'webhook-craft' ),
			help: __(
				'Off by default. When on, users who can manage flows can let an agent list flows and read how each is built. The destination (address, headers and credential) is never shown, nor any typed text that looks like a web address or an email address. Keep secrets in credentials, not in typed payload text.',
				'webhook-craft'
			),
		},
		drafts: {
			label: __( 'Write drafts', 'webhook-craft' ),
			help: __(
				'Off by default. When on, users who can manage flows can let an agent create a new flow as a disabled draft, or change a flow’s draft. An agent cannot set a destination, publish, enable or send: a person reviews and publishes the draft. What a live flow sends does not change until then.',
				'webhook-craft'
			),
		},
		logs: {
			label: __( 'Delivery logs', 'webhook-craft' ),
			help: __(
				'Off by default. When on, users who can view logs can let an agent list deliveries and explain why one failed, from its status, times, attempts, HTTP status codes and error codes. Requests, responses, addresses and headers are never shown.',
				'webhook-craft'
			),
		},
		mcp: {
			label: __( 'Also offer to MCP clients', 'webhook-craft' ),
			help: __(
				'Off by default. When on, the discovery, read flows and delivery log tools that are switched on above are also offered to MCP clients, such as desktop AI apps, through the MCP Adapter plugin. Write drafts is never offered to MCP. This switch turns no tool on by itself, and every call has the same checks, limit and activity log.',
				'webhook-craft'
			),
		},
	};
}

/**
 * Agent access (docs/PHASE_6_PLAN.md D79; ADR-0029, ADR-0030): which groups of agent tools are
 * switched on. Every switch is off by default and independent, and a tool whose switch is off
 * does not exist for agents. Saving changes a local setting only and never sends a request.
 *
 * @param props        Props.
 * @param props.client REST client.
 */
export function AgentControls( { client }: { client: Client } ) {
	const [ settings, setSettings ] = useState< Settings | null >( null );
	const [ switches, setSwitches ] = useState< AgentSwitches >( {
		discovery: false,
		read: false,
		drafts: false,
		logs: false,
		mcp: false,
	} );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );

	const show = useCallback( ( result: Settings ) => {
		setSettings( result );
		setSwitches( {
			discovery: result.agentAccess.discovery,
			read: result.agentAccess.read,
			drafts: result.agentAccess.drafts,
			logs: result.agentAccess.logs,
			mcp: result.agentAccess.mcp,
		} );
	}, [] );

	useEffect( () => {
		let current = true;
		getSettings( client ).then(
			( result ) => current && show( result ),
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, show ] );

	const groups = Object.keys( switches ) as AgentSwitch[];
	const changed =
		settings !== null &&
		groups.some(
			( group ) => switches[ group ] !== settings.agentAccess[ group ]
		);
	const text = agentSwitchText();

	const save = async () => {
		if ( settings === null ) {
			return;
		}
		setBusy( true );
		setError( null );
		setNotice( null );
		try {
			show(
				await updateSettings( client, {
					agentAccess: { ...switches },
				} )
			);
			setNotice( __( 'Agent access saved.', 'webhook-craft' ) );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
		}
		setBusy( false );
	};

	return (
		<Card className="webhook-craft-agents">
			<CardHeader>
				<h2>{ __( 'Agent access', 'webhook-craft' ) }</h2>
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
				{ settings === null && error === null && <Spinner /> }
				{ settings !== null && (
					<>
						<p>
							{ __(
								'AI agents and other tools signed in as a user of this site can use Webhook Craft tools through the WordPress Abilities API. Each tool checks the user’s permissions on every call, is limited to 60 calls a minute per user, and is recorded in an activity log without its data. No tool can send a webhook, publish or enable a flow, change a destination or read a credential.',
								'webhook-craft'
							) }
						</p>
						{ ! settings.agentAccess.available && (
							<Notice status="info" isDismissible={ false }>
								{ __(
									'Agent tools need WordPress 6.9 or later. On this site they are not available, and everything else works as usual.',
									'webhook-craft'
								) }
							</Notice>
						) }
						{ groups.map( ( group ) => (
							<CheckboxControl
								key={ group }
								__nextHasNoMarginBottom
								label={ text[ group ].label }
								help={ text[ group ].help }
								checked={ switches[ group ] }
								onChange={ ( on: boolean ) =>
									setSwitches( ( current ) => ( {
										...current,
										[ group ]: on,
									} ) )
								}
							/>
						) ) }
						<div className="webhook-craft-data-actions">
							<FocusableButton
								variant="primary"
								isBusy={ busy }
								disabled={ busy || ! changed }
								onClick={ save }
							>
								{ __( 'Save agent access', 'webhook-craft' ) }
							</FocusableButton>
						</div>
					</>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * Why the AI assistant can or cannot be used (ADR-0032 §1), in words.
 *
 * @param state     The state.
 * @param providers Names of the providers set up.
 */
export function aiStateText( state: AiState, providers: string[] ): string {
	switch ( state ) {
		case 'unsupported_wordpress':
			return __(
				'The AI assistant needs WordPress 7.0 or later. On this site it is not available, and everything else works as usual.',
				'webhook-craft'
			);
		case 'disabled_by_site':
			return __(
				'AI features are turned off for this whole site, by the WP_AI_SUPPORT setting or a plugin. The assistant is not available.',
				'webhook-craft'
			);
		case 'no_provider':
			return __(
				'No AI provider is set up. An administrator can add one under Settings › Connectors. Webhook Craft never asks for or stores an AI key.',
				'webhook-craft'
			);
		case 'switched_off':
			return sprintf(
				/* translators: %s: AI provider names, such as "Anthropic, OpenAI". */
				__(
					'Off. Provider set up in Settings › Connectors: %s.',
					'webhook-craft'
				),
				providers.join( ', ' )
			);
		default:
			return sprintf(
				/* translators: %s: AI provider names, such as "Anthropic, OpenAI". */
				__(
					'On. Requests go to the provider set up in Settings › Connectors: %s.',
					'webhook-craft'
				),
				providers.join( ', ' )
			);
	}
}

/**
 * The AI assistant switch (D94; ADR-0032 §1). Off by default. Switching it on only lets
 * administrators ask for proposals; saving never contacts a provider.
 *
 * @param props        Props.
 * @param props.client REST client.
 */
/**
 * The AI assistant card: its disclosure, its state and its switch.
 *
 * @param props          Props.
 * @param props.client   Client.
 * @param props.onChange Told the assistant's state whenever it is read or saved.
 */
export function AiControls( {
	client,
	onChange,
}: {
	client: Client;
	onChange?: ( ( assistant: AiAssistant ) => void ) | undefined;
} ) {
	const [ settings, setSettings ] = useState< Settings | null >( null );
	const [ on, setOn ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );

	const show = useCallback(
		( result: Settings ) => {
			setSettings( result );
			setOn( result.aiAssistant.enabled );
			onChange?.( result.aiAssistant );
		},
		[ onChange ]
	);

	useEffect( () => {
		let current = true;
		getSettings( client ).then(
			( result ) => current && show( result ),
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, show ] );

	const assistant = settings?.aiAssistant;
	// The switch can be changed once WordPress, the site and a provider allow the assistant.
	const usable =
		assistant !== undefined &&
		( assistant.state === 'switched_off' || assistant.state === 'ready' );

	const save = async () => {
		setBusy( true );
		setError( null );
		setNotice( null );
		try {
			show( await updateSettings( client, { aiAssistant: on } ) );
			setNotice( __( 'AI assistant setting saved.', 'webhook-craft' ) );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
		}
		setBusy( false );
	};

	return (
		<Card className="webhook-craft-ai">
			<CardHeader>
				<h2>{ __( 'AI assistant', 'webhook-craft' ) }</h2>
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
				{ settings === null && error === null && <Spinner /> }
				{ assistant !== undefined && (
					<>
						<p>
							{ __(
								'The assistant drafts flows and field formatting from a description you type. It only proposes: you review a proposal and choose whether to apply it to a draft. Publishing, switching on, test sends, destinations and credentials stay manual.',
								'webhook-craft'
							) }
						</p>
						<p>
							{ __(
								'When you ask, your description, the list of available fields and formatters, and the flow’s draft without its destination, web addresses or emails are sent to your AI provider, which may charge for it. The plugin adds no orders, customers, deliveries or credentials, so do not type personal data or secrets into your description or the payload. An unusable reply is retried once, and the provider may charge for both calls. Each administrator can ask 10 times an hour; only the outcome and token counts are kept, never the text.',
								'webhook-craft'
							) }
						</p>
						<Notice
							status={
								assistant.state === 'ready' ? 'success' : 'info'
							}
							isDismissible={ false }
						>
							{ aiStateText(
								assistant.state,
								assistant.providers.map(
									( provider ) => provider.name
								)
							) }
						</Notice>
						{ usable && (
							<>
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ __(
										'Let administrators use the AI assistant',
										'webhook-craft'
									) }
									checked={ on }
									onChange={ ( value: boolean ) =>
										setOn( value )
									}
								/>
								<div className="webhook-craft-data-actions">
									<FocusableButton
										variant="primary"
										isBusy={ busy }
										disabled={
											busy || on === assistant.enabled
										}
										onClick={ save }
									>
										{ __(
											'Save AI assistant',
											'webhook-craft'
										) }
									</FocusableButton>
								</div>
							</>
						) }
					</>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * The agent tool calls of the last day (ADR-0029), in words.
 *
 * @param agents  Agent health.
 * @param unknown Label for an unknown count.
 */
function agentsLabel( agents: Health[ 'agents' ], unknown: string ): string {
	if ( ! agents.available ) {
		return __(
			'Not available (needs WordPress 6.9 or later)',
			'webhook-craft'
		);
	}
	if ( agents.lastDay === null ) {
		return unknown;
	}
	if ( agents.lastDay.calls === 0 ) {
		return __( 'None', 'webhook-craft' );
	}
	return sprintf(
		/* translators: 1: number of calls, 2: number refused. */
		__( '%1$d (%2$d refused or failed)', 'webhook-craft' ),
		agents.lastDay.calls,
		agents.lastDay.refused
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
						__( 'Overdue deliveries', 'webhook-craft' ),
						health.queue.overdue === null
							? unknown
							: String( health.queue.overdue ),
					],
					[
						__(
							'Failed or uncertain (last 24 hours)',
							'webhook-craft'
						),
						health.queue.problemsLastDay === null
							? unknown
							: String( health.queue.problemsLastDay ),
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
						__( 'Retention', 'webhook-craft' ),
						health.retention.lastRunAt === null
							? sprintf(
									/* translators: %d: number of days. */
									__(
										'%d days (not run yet)',
										'webhook-craft'
									),
									health.retention.days
								)
							: sprintf(
									/* translators: 1: number of days, 2: time, 3: number of deliveries. */
									__(
										'%1$d days (last run %2$s, %3$d purged)',
										'webhook-craft'
									),
									health.retention.days,
									timeLabel( health.retention.lastRunAt ),
									health.retention.lastPurged
								),
					],
					[
						__( 'Expired waiting deliveries', 'webhook-craft' ),
						expiredLabel( health.retention, unknown ),
					],
					[
						__( 'Kept, too large to purge', 'webhook-craft' ),
						health.retention.tooLarge === 0
							? __( 'None', 'webhook-craft' )
							: sprintf(
									/* translators: %d: number of delivery families. */
									_n(
										'%d delivery with more than 500 replays',
										'%d deliveries with more than 500 replays',
										health.retention.tooLarge,
										'webhook-craft'
									),
									health.retention.tooLarge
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
						__(
							'Agent tool calls (last 24 hours)',
							'webhook-craft'
						),
						agentsLabel( health.agents, unknown ),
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
				{ health !== null && <HealthAlerts health={ health } /> }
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

/**
 * Warnings for the health facts that need someone to act: deliveries that are due but not
 * being sent, and deliveries that failed recently.
 *
 * @param props        Props.
 * @param props.health Health facts.
 */
function HealthAlerts( { health }: { health: Health } ) {
	const overdue = health.queue.overdue ?? 0;
	const problems = health.queue.problemsLastDay ?? 0;

	return (
		<>
			{ overdue > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of deliveries. */
						_n(
							'%d delivery has been due for more than 15 minutes but has not been sent.',
							'%d deliveries have been due for more than 15 minutes but have not been sent.',
							overdue,
							'webhook-craft'
						),
						overdue
					) }{ ' ' }
					{ health.scheduler.wpCronDisabled
						? __(
								'WP-Cron is disabled on this site, so a server cron job must run it every minute. Check that the cron job is set up and running.',
								'webhook-craft'
							)
						: __(
								'Deliveries are sent by background jobs that WP-Cron starts when the site gets visits. On a quiet site, or when the site cannot call itself, they stop. Set up a server cron job that runs WP-Cron every minute.',
								'webhook-craft'
							) }
				</Notice>
			) }
			{ problems > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of deliveries. */
						_n(
							'%d delivery failed or ended uncertain in the last 24 hours.',
							'%d deliveries failed or ended uncertain in the last 24 hours.',
							problems,
							'webhook-craft'
						),
						problems
					) }{ ' ' }
					<Button
						variant="link"
						onClick={ () =>
							navigate( { view: 'deliveries', status: 'failed' } )
						}
					>
						{ __( 'Show failed deliveries', 'webhook-craft' ) }
					</Button>
				</Notice>
			) }
		</>
	);
}
