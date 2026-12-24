/**
 * WordPress dependencies
 */
import {
	Button,
	CheckboxControl,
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
import { FocusableButton } from '../components/FocusableButton';
import type { Client } from '../api/client';
import {
	WAITING_STATES,
	cancelDelivery,
	getDelivery,
	replayDelivery,
	revealDelivery,
} from '../api/deliveries';
import type {
	DeliveryDetail as Detail,
	RevealedRequest,
} from '../api/deliveries';
import type { TriggerInfo } from '../api/flows';
import {
	attemptOutcomeLabel,
	deliveryStateLabel,
	resultHint,
	resultLabel,
	timeLabel,
} from '../labels';
import { failureMessage } from '../messages';
import { navigate } from '../router';

interface Props {
	client: Client;
	id: number;
	/** Whether the user may cancel and replay (`webhook_craft_replay`). */
	canReplay: boolean;
	/** Whether the user may open flows. */
	canReadFlows: boolean;
	/** Whether the user may reveal a request's values (`webhook_craft_view_sensitive`). */
	canReveal?: boolean;
	/** Triggers, to name the delivery's trigger; IDs are shown without them. */
	triggers?: readonly TriggerInfo[];
}

/**
 * Why a replay is not offered, in words.
 *
 * @param blocker Stable code.
 */
function blockerLabel( blocker: string ): string {
	switch ( blocker ) {
		case 'webhook_craft_delivery_not_replayable':
			return __(
				'Only a finished live delivery can be replayed; tests and deliveries still waiting cannot.',
				'webhook-craft'
			);
		case 'webhook_craft_delivery_request_erased':
			return __(
				'The stored request was erased, so it cannot be replayed.',
				'webhook-craft'
			);
		case 'webhook_craft_flow_disabled':
			return __(
				'The flow is disabled or deleted. Enable it to replay its deliveries.',
				'webhook-craft'
			);
		case 'webhook_craft_credential_unavailable':
			return __( 'The credential it used was revoked.', 'webhook-craft' );
		default:
			return blocker;
	}
}

/**
 * One delivery: what was sent (masked), each attempt, cancel or replay (ADR-0021), and an
 * audited reveal of the request (ADR-0028).
 *
 * @param props              Props.
 * @param props.client
 * @param props.id
 * @param props.canReplay
 * @param props.canReadFlows
 * @param props.canReveal
 * @param props.triggers
 */
export function DeliveryDetail( {
	client,
	id,
	canReplay,
	canReadFlows,
	canReveal = false,
	triggers = [],
}: Props ) {
	const [ detail, setDetail ] = useState< Detail | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ replayed, setReplayed ] = useState< number | null >( null );
	const [ dialog, setDialog ] = useState<
		'cancel' | 'replay' | 'reveal' | null
	>( null );
	// Kept only while this screen shows it; never stored.
	const [ revealed, setRevealed ] = useState< RevealedRequest | null >(
		null
	);
	const [ reload, setReload ] = useState( 0 );

	const refresh = useCallback(
		() => setReload( ( value ) => value + 1 ),
		[]
	);

	useEffect( () => {
		let current = true;
		getDelivery( client, id ).then(
			( result ) => {
				// A message from an action stays: the reload follows it.
				if ( current ) {
					setDetail( result );
				}
			},
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, id, reload ] );

	const back = (
		<div className="webhook-craft-screen-header">
			<Button
				variant="link"
				onClick={ () => navigate( { view: 'deliveries' } ) }
			>
				{ __( '← All deliveries', 'webhook-craft' ) }
			</Button>
		</div>
	);

	if ( detail === null ) {
		return (
			<div className="webhook-craft-delivery">
				{ back }
				{ error === null ? (
					<Spinner />
				) : (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
			</div>
		);
	}

	const waiting = WAITING_STATES.includes( detail.status );
	const hint = resultHint( detail );
	const flowLabel =
		detail.flowName === null
			? sprintf(
					/* translators: %d: flow ID. */
					__( 'Flow #%d', 'webhook-craft' ),
					detail.flowId ?? 0
				)
			: detail.flowName;
	const request = detail.request;

	return (
		<div className="webhook-craft-delivery">
			{ back }
			<h1>
				{ sprintf(
					/* translators: %d: delivery ID. */
					__( 'Delivery #%d', 'webhook-craft' ),
					detail.id
				) }
			</h1>
			{ error !== null && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }{ ' ' }
					<Button
						variant="link"
						onClick={ () => {
							setError( null );
							refresh();
						} }
					>
						{ __( 'Reload', 'webhook-craft' ) }
					</Button>
				</Notice>
			) }
			{ notice !== null && (
				<Notice status="success" onRemove={ () => setNotice( null ) }>
					{ notice }
					{ replayed !== null && (
						<>
							{ ' ' }
							<Button
								variant="link"
								onClick={ () =>
									navigate( {
										view: 'delivery',
										id: replayed,
									} )
								}
							>
								{ sprintf(
									/* translators: %d: delivery ID. */
									__( 'Open delivery #%d', 'webhook-craft' ),
									replayed
								) }
							</Button>
						</>
					) }
				</Notice>
			) }
			<table className="widefat striped webhook-craft-facts">
				<tbody>
					<tr>
						<th scope="row">{ __( 'State', 'webhook-craft' ) }</th>
						<td>{ deliveryStateLabel( detail.status ) }</td>
					</tr>
					<tr>
						<th scope="row">{ __( 'Kind', 'webhook-craft' ) }</th>
						<td>
							{ detail.isTest
								? __( 'Test send', 'webhook-craft' )
								: __( 'Live', 'webhook-craft' ) }
							{ detail.parentId !== null && (
								<>
									{ ' · ' }
									<Button
										variant="link"
										onClick={ () =>
											detail.parentId !== null &&
											navigate( {
												view: 'delivery',
												id: detail.parentId,
											} )
										}
									>
										{ sprintf(
											/* translators: %d: delivery ID. */
											__(
												'Replay of delivery #%d',
												'webhook-craft'
											),
											detail.parentId
										) }
									</Button>{ ' ' }
									{ detail.replayMode === 'preserve'
										? __(
												'(same idempotency key)',
												'webhook-craft'
											)
										: __(
												'(new idempotency key)',
												'webhook-craft'
											) }
								</>
							) }
						</td>
					</tr>
					<tr>
						<th scope="row">{ __( 'Flow', 'webhook-craft' ) }</th>
						<td>
							{ detail.flowId === null &&
								__( 'Deleted flow', 'webhook-craft' ) }
							{ detail.flowId !== null && canReadFlows && (
								<Button
									variant="link"
									onClick={ () =>
										detail.flowId !== null &&
										navigate( {
											view: 'flow',
											id: detail.flowId,
										} )
									}
								>
									{ flowLabel }
								</Button>
							) }
							{ detail.flowId !== null &&
								! canReadFlows &&
								flowLabel }
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Trigger and source', 'webhook-craft' ) }
						</th>
						<td>
							{ detail.triggerId === null
								? '—'
								: ( triggers.find(
										( entry ) =>
											entry.id === detail.triggerId
									)?.label ?? detail.triggerId ) }
							{ detail.source !== null && (
								<>
									{ ' · ' }
									{ detail.source.type }
									{ detail.source.id !== null &&
										` #${ detail.source.id }` }
								</>
							) }
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Attempts', 'webhook-craft' ) }
						</th>
						<td>
							{ sprintf(
								/* translators: 1: attempts made, 2: attempts allowed. */
								__( '%1$d of %2$d', 'webhook-craft' ),
								detail.attemptCount,
								detail.maxAttempts
							) }
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Last result', 'webhook-craft' ) }
						</th>
						<td>
							{ resultLabel(
								detail.lastHttpStatus,
								detail.lastErrorCode
							) }
							{ detail.lastErrorCode !== null && (
								<>
									{ ' ' }
									<code className="webhook-craft-issue-code">
										{ detail.lastErrorCode }
									</code>
								</>
							) }
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Created', 'webhook-craft' ) }
						</th>
						<td>{ timeLabel( detail.createdAt ) }</td>
					</tr>
					{ detail.nextAttemptAt !== null && waiting && (
						<tr>
							<th scope="row">
								{ __( 'Next attempt', 'webhook-craft' ) }
							</th>
							<td>{ timeLabel( detail.nextAttemptAt ) }</td>
						</tr>
					) }
					{ detail.terminalAt !== null && (
						<tr>
							<th scope="row">
								{ __( 'Finished', 'webhook-craft' ) }
							</th>
							<td>{ timeLabel( detail.terminalAt ) }</td>
						</tr>
					) }
					<tr>
						<th scope="row">
							{ __( 'Delivery ID (UUID)', 'webhook-craft' ) }
						</th>
						<td>
							<code>{ detail.uuid }</code>
						</td>
					</tr>
				</tbody>
			</table>
			{ hint !== null && (
				<Notice status="info" isDismissible={ false }>
					{ hint }
				</Notice>
			) }
			{ detail.status === 'delivered' && (
				<p className="description">
					{ __(
						'Accepted means the destination answered with success. It does not prove the receiver processed the data.',
						'webhook-craft'
					) }
				</p>
			) }
			{ detail.status === 'unknown' && (
				<p className="description">
					{ __(
						'No answer was received after the request may have been sent, so it may or may not have arrived. Check the receiver before replaying.',
						'webhook-craft'
					) }
				</p>
			) }

			<h2>{ __( 'Request', 'webhook-craft' ) }</h2>
			{ request === null ? (
				<p>
					{ detail.hasRequest
						? __(
								'The stored request cannot be read.',
								'webhook-craft'
							)
						: __(
								'No request is stored: it was never prepared, or it was erased.',
								'webhook-craft'
							) }
				</p>
			) : (
				<table className="widefat striped webhook-craft-facts">
					<tbody>
						<tr>
							<th scope="row">
								{ __( 'Method and address', 'webhook-craft' ) }
							</th>
							<td>
								<code>
									{ request.method } { request.urlMasked }
								</code>
							</td>
						</tr>
						<tr>
							<th scope="row">
								{ __( 'Header names', 'webhook-craft' ) }
							</th>
							<td>
								{ request.headerNames.length === 0
									? '—'
									: request.headerNames.join( ', ' ) }
							</td>
						</tr>
						<tr>
							<th scope="row">
								{ __( 'Body', 'webhook-craft' ) }
							</th>
							<td>
								{ request.bodyBytes === null
									? __( 'No body', 'webhook-craft' )
									: sprintf(
											/* translators: 1: content type, 2: size in bytes. */
											_n(
												'%1$s, %2$d byte (not shown)',
												'%1$s, %2$d bytes (not shown)',
												request.bodyBytes,
												'webhook-craft'
											),
											request.contentType ?? '—',
											request.bodyBytes
										) }
							</td>
						</tr>
						<tr>
							<th scope="row">
								{ __( 'Authentication', 'webhook-craft' ) }
							</th>
							<td>{ request.authentication }</td>
						</tr>
						<tr>
							<th scope="row">
								{ __( 'Idempotency header', 'webhook-craft' ) }
							</th>
							<td>
								{ request.idempotencyHeader
									? __( 'Sent', 'webhook-craft' )
									: __( 'Not sent', 'webhook-craft' ) }
							</td>
						</tr>
					</tbody>
				</table>
			) }

			{ request !== null && canReveal && revealed === null && (
				<p>
					<Button
						variant="secondary"
						onClick={ () => setDialog( 'reveal' ) }
					>
						{ __( 'Reveal request…', 'webhook-craft' ) }
					</Button>
				</p>
			) }
			{ revealed !== null && (
				<RevealedPanel
					revealed={ revealed }
					onHide={ () => setRevealed( null ) }
				/>
			) }

			<h2>{ __( 'Attempts', 'webhook-craft' ) }</h2>
			{ detail.attempts.length === 0 ? (
				<p>{ __( 'No attempt yet.', 'webhook-craft' ) }</p>
			) : (
				<ol className="webhook-craft-attempts">
					{ detail.attempts.map( ( attempt ) => (
						<li key={ attempt.attemptNo }>
							{ attempt.durationMs === null
								? sprintf(
										/* translators: 1: attempt number, 2: outcome, 3: HTTP status or error code, 4: start time. */
										__(
											'Attempt %1$d: %2$s · %3$s · %4$s',
											'webhook-craft'
										),
										attempt.attemptNo,
										attemptOutcomeLabel( attempt.outcome ),
										resultLabel(
											attempt.httpStatus,
											attempt.errorCode
										),
										timeLabel( attempt.startedAt )
									)
								: sprintf(
										/* translators: 1: attempt number, 2: outcome, 3: HTTP status or error code, 4: start time, 5: duration in milliseconds. */
										__(
											'Attempt %1$d: %2$s · %3$s · %4$s · %5$d ms',
											'webhook-craft'
										),
										attempt.attemptNo,
										attemptOutcomeLabel( attempt.outcome ),
										resultLabel(
											attempt.httpStatus,
											attempt.errorCode
										),
										timeLabel( attempt.startedAt ),
										attempt.durationMs
									) }
						</li>
					) ) }
				</ol>
			) }

			{ canReplay && (
				<div className="webhook-craft-delivery-actions">
					<h2>{ __( 'Actions', 'webhook-craft' ) }</h2>
					{ waiting && (
						<Button
							variant="secondary"
							isDestructive
							onClick={ () => setDialog( 'cancel' ) }
						>
							{ __( 'Cancel delivery', 'webhook-craft' ) }
						</Button>
					) }
					{ detail.replay.blocker === null ? (
						<Button
							variant="secondary"
							onClick={ () => setDialog( 'replay' ) }
						>
							{ __( 'Replay…', 'webhook-craft' ) }
						</Button>
					) : (
						! waiting && (
							<p className="description">
								{ blockerLabel( detail.replay.blocker ) }
							</p>
						)
					) }
				</div>
			) }

			{ dialog === 'cancel' && (
				<CancelDialog
					onClose={ () => setDialog( null ) }
					onConfirm={ async () => {
						setDialog( null );
						try {
							await cancelDelivery( client, detail.id );
							setReplayed( null );
							setNotice(
								__( 'Delivery cancelled.', 'webhook-craft' )
							);
						} catch ( failure ) {
							setError( failureMessage( failure ) );
						}
						refresh();
					} }
				/>
			) }
			{ dialog === 'reveal' && (
				<RevealDialog
					onClose={ () => setDialog( null ) }
					onConfirm={ async () => {
						setDialog( null );
						try {
							setRevealed(
								await revealDelivery( client, detail.id )
							);
						} catch ( failure ) {
							setError( failureMessage( failure ) );
						}
					} }
				/>
			) }
			{ dialog === 'replay' && (
				<ReplayDialog
					detail={ detail }
					onClose={ () => setDialog( null ) }
					onConfirm={ async ( mode ) => {
						setDialog( null );
						try {
							const queued = await replayDelivery(
								client,
								detail.id,
								mode,
								detail.replay.count
							);
							setReplayed( queued.id );
							setNotice(
								__(
									'Replay queued. It is sent when its turn comes, if sending is allowed.',
									'webhook-craft'
								)
							);
						} catch ( failure ) {
							setError( failureMessage( failure ) );
						}
						// Reloaded either way: a conflict means the replay count changed.
						refresh();
					} }
				/>
			) }
		</div>
	);
}

/**
 * Revealing asks the user to accept that the request may hold personal data, and says that
 * the reveal is recorded.
 *
 * @param props           Props.
 * @param props.onClose   Closes without revealing.
 * @param props.onConfirm Reveals.
 */
function RevealDialog( {
	onClose,
	onConfirm,
}: {
	onClose: () => void;
	onConfirm: () => void;
} ) {
	return (
		<Modal
			className="webhook-craft-modal"
			title={ __( 'Reveal this request?', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'The full address, header values and body are shown. They may contain personal data or secrets in the address. Your user name and the time are recorded; the content is not.',
					'webhook-craft'
				) }
			</p>
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Cancel', 'webhook-craft' ) }
				</Button>
				<Button variant="primary" onClick={ onConfirm }>
					{ __( 'Reveal request', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * A revealed request. Credentials are never part of it: only the authentication type.
 *
 * @param props          Props.
 * @param props.revealed The request.
 * @param props.onHide   Hides it.
 */
function RevealedPanel( {
	revealed,
	onHide,
}: {
	revealed: RevealedRequest;
	onHide: () => void;
} ) {
	return (
		<section
			className="webhook-craft-revealed"
			aria-label={ __( 'Revealed request', 'webhook-craft' ) }
		>
			<h3>{ __( 'Revealed request', 'webhook-craft' ) }</h3>
			<table className="widefat striped webhook-craft-facts">
				<tbody>
					<tr>
						<th scope="row">
							{ __( 'Method and address', 'webhook-craft' ) }
						</th>
						<td>
							<code>
								{ revealed.method } { revealed.url }
							</code>
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Headers', 'webhook-craft' ) }
						</th>
						<td>
							{ revealed.headers.length === 0 ? (
								'—'
							) : (
								<ul>
									{ revealed.headers.map(
										( header, index ) => (
											<li key={ index }>
												<code>
													{ header.name }:{ ' ' }
													{ header.value }
												</code>
											</li>
										)
									) }
								</ul>
							) }
						</td>
					</tr>
					<tr>
						<th scope="row">
							{ __( 'Authentication', 'webhook-craft' ) }
						</th>
						<td>
							{ sprintf(
								/* translators: %s: authentication type. */
								__(
									'%s (added when sending; never shown)',
									'webhook-craft'
								),
								revealed.authentication
							) }
						</td>
					</tr>
				</tbody>
			</table>
			<h4>{ __( 'Body', 'webhook-craft' ) }</h4>
			{ revealed.bodyBytes === null && (
				<p>{ __( 'No body', 'webhook-craft' ) }</p>
			) }
			{ revealed.bodyBytes !== null && revealed.body === null && (
				<p>
					{ __(
						'The body is not text and cannot be shown.',
						'webhook-craft'
					) }
				</p>
			) }
			{ revealed.body !== null && (
				<pre className="webhook-craft-revealed-body" tabIndex={ 0 }>
					{ revealed.body }
				</pre>
			) }
			<Button variant="secondary" onClick={ onHide }>
				{ __( 'Hide request', 'webhook-craft' ) }
			</Button>
		</section>
	);
}

function CancelDialog( {
	onClose,
	onConfirm,
}: {
	onClose: () => void;
	onConfirm: () => void;
} ) {
	return (
		<Modal
			className="webhook-craft-modal"
			title={ __( 'Cancel this delivery?', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'It will not be sent or retried. This cannot be undone.',
					'webhook-craft'
				) }
			</p>
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Keep it', 'webhook-craft' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ onConfirm }>
					{ __( 'Cancel delivery', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Replaying asks the administrator to accept that the receiver may get the data twice, and
 * to choose the idempotency key: the original one lets a receiver that honours it drop the
 * duplicate.
 *
 * @param props           Props.
 * @param props.detail    Delivery.
 * @param props.onClose   Closes without replaying.
 * @param props.onConfirm Replays with the chosen key mode.
 */
function ReplayDialog( {
	detail,
	onClose,
	onConfirm,
}: {
	detail: Detail;
	onClose: () => void;
	onConfirm: ( mode: 'preserve' | 'new' ) => void;
} ) {
	const canPreserve = detail.request?.idempotencyHeader === true;
	const [ mode, setMode ] = useState< 'preserve' | 'new' >(
		detail.replay.defaultMode ?? ( canPreserve ? 'preserve' : 'new' )
	);
	const [ accepted, setAccepted ] = useState( false );

	return (
		<Modal
			className="webhook-craft-modal"
			title={ __( 'Replay this delivery?', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'The same stored request is queued again, to the same destination.',
					'webhook-craft'
				) }
			</p>
			{ detail.request !== null && (
				<p>
					<code>
						{ detail.request.method } { detail.request.urlMasked }
					</code>
				</p>
			) }
			{ detail.replay.count > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of earlier replays. */
						_n(
							'It was already replayed %d time.',
							'It was already replayed %d times.',
							detail.replay.count,
							'webhook-craft'
						),
						detail.replay.count
					) }
				</Notice>
			) }
			{ canPreserve && (
				<RadioControl
					label={ __( 'Idempotency key', 'webhook-craft' ) }
					selected={ mode }
					options={ [
						{
							value: 'preserve',
							label: __(
								'Keep the original key, so a receiver that checks it can ignore a duplicate',
								'webhook-craft'
							),
						},
						{
							value: 'new',
							label: __(
								'Use a new key, so the receiver treats it as a new delivery',
								'webhook-craft'
							),
						},
					] }
					onChange={ ( value: string ) =>
						setMode( value === 'preserve' ? 'preserve' : 'new' )
					}
				/>
			) }
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I understand the receiver may get this data twice.',
					'webhook-craft'
				) }
				checked={ accepted }
				onChange={ setAccepted }
			/>
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Cancel', 'webhook-craft' ) }
				</Button>
				<FocusableButton
					variant="primary"
					disabled={ ! accepted }
					onClick={ () => onConfirm( canPreserve ? mode : 'new' ) }
				>
					{ __( 'Queue replay', 'webhook-craft' ) }
				</FocusableButton>
			</div>
		</Modal>
	);
}
