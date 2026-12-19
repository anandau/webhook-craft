/**
 * WordPress dependencies
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { sendTest } from '../api/deliveries';
import { listSamples, preview } from '../api/flows';
import type { FlowDetail, PreviewResult, Sample } from '../api/flows';
import { IssueList } from '../components/IssueList';
import { stepLabel } from '../editor/trace';
import { navigate } from '../router';
import { formatJsonText } from '../json/strict';
import { failureMessage } from '../messages';

interface Props {
	client: Client;
	flow: FlowDetail;
	triggerId: string;
	/** Definition text with unsaved changes, or null to preview the stored flow. */
	unsaved: string | null;
	/** Whether a field holds text that is not accepted, so neither version is what is on screen. */
	blocked?: boolean;
	/** Whether the user may queue test sends (send tests and manage flows). */
	canSendTests?: boolean;
	/** Whether the user may open delivery history. */
	canViewLogs?: boolean;
	/** Told of each preview result, and of null once it no longer describes the screen. */
	onResult?: ( result: PreviewResult | null ) => void;
	onClose: () => void;
}

function sampleKey( sample: Sample ): string {
	return `${ sample.kind }:${ sample.id }`;
}

/**
 * Runs the flow against a sample on the server and shows what it would send: the payload,
 * and the request with its address masked and header names only. Nothing is sent and
 * nothing is stored (ADR-0019 §3).
 *
 * @param props              Props.
 * @param props.client
 * @param props.flow
 * @param props.triggerId
 * @param props.unsaved
 * @param props.blocked
 * @param props.canSendTests
 * @param props.canViewLogs
 * @param props.onResult
 * @param props.onClose
 */
export function PreviewPanel( {
	client,
	flow,
	triggerId,
	unsaved,
	blocked = false,
	canSendTests = false,
	canViewLogs = false,
	onResult,
	onClose,
}: Props ) {
	const [ samples, setSamples ] = useState< Sample[] | null >( null );
	const [ chosen, setChosen ] = useState( '' );
	const [ result, setResult ] = useState< PreviewResult | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ running, setRunning ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ queued, setQueued ] = useState< number | null >( null );
	const [ testError, setTestError ] = useState< string | null >( null );
	// Answers to an earlier run, or for an earlier definition, are ignored.
	const run = useRef( 0 );

	useEffect( () => {
		let current = true;
		setSamples( null );
		if ( triggerId === '' ) {
			setSamples( [] );
			return undefined;
		}

		listSamples( client, triggerId ).then(
			( items ) => {
				if ( current ) {
					setSamples( items );
					setChosen(
						items[ 0 ] === undefined ? '' : sampleKey( items[ 0 ] )
					);
				}
			},
			( failure ) => current && setError( failureMessage( failure ) )
		);
		return () => {
			current = false;
		};
	}, [ client, triggerId ] );

	useEffect( () => {
		run.current++;
		setResult( null );
	}, [ unsaved, flow.lockVersion, chosen ] );

	useEffect( () => {
		onResult?.( result );
	}, [ result, onResult ] );

	// Closing the panel takes its marks off the builder rows.
	useEffect( () => () => onResult?.( null ), [ onResult ] );

	const sample = samples?.find( ( item ) => sampleKey( item ) === chosen );

	const start = async () => {
		if ( sample === undefined ) {
			return;
		}

		const ticket = ++run.current;
		setRunning( true );
		setError( null );
		try {
			const answer = await preview(
				client,
				unsaved === null
					? { flowId: flow.id, lock: flow.lockVersion }
					: { definition: unsaved },
				sample
			);
			if ( ticket === run.current ) {
				setResult( answer );
			}
		} catch ( failure ) {
			if ( ticket === run.current ) {
				setError( failureMessage( failure ) );
			}
		}
		setRunning( false );
	};

	return (
		<aside
			className="webhook-craft-preview"
			aria-label={ __( 'Preview', 'webhook-craft' ) }
		>
			<div className="webhook-craft-preview-header">
				<h2>{ __( 'Preview', 'webhook-craft' ) }</h2>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Close', 'webhook-craft' ) }
				</Button>
			</div>
			<p className="description">
				{ unsaved === null
					? __(
							'Previews the saved flow. Nothing is sent.',
							'webhook-craft'
						)
					: __(
							'Previews your unsaved changes. Nothing is sent or saved.',
							'webhook-craft'
						) }
			</p>
			{ samples === null ? (
				<Spinner />
			) : (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Sample', 'webhook-craft' ) }
					value={ chosen }
					options={ samples.map( ( item ) => ( {
						value: sampleKey( item ),
						label: item.label,
					} ) ) }
					onChange={ setChosen }
				/>
			) }
			{ blocked && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Fix the fields marked with ! to preview what is on screen.',
						'webhook-craft'
					) }
				</Notice>
			) }
			<Button
				variant="primary"
				onClick={ () => void start() }
				isBusy={ running }
				disabled={ running || blocked || sample === undefined }
			>
				{ __( 'Run preview', 'webhook-craft' ) }
			</Button>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ result !== null && <Outcome result={ result } /> }
			{ canSendTests && (
				<div className="webhook-craft-test-send">
					<h3>{ __( 'Test send', 'webhook-craft' ) }</h3>
					<p className="description">
						{ flow.activeRevision === null
							? __(
									'Publish the flow to send a test. A test sends the published revision.',
									'webhook-craft'
								)
							: sprintf(
									/* translators: %d: revision number. */
									__(
										'Sends one real request with published revision %d and the chosen sample, with one attempt. Unsaved changes and the saved draft are not part of it.',
										'webhook-craft'
									),
									flow.activeRevision.revisionNo
								) }
					</p>
					{ testError !== null && (
						<Notice
							status="error"
							onRemove={ () => setTestError( null ) }
						>
							{ testError }
						</Notice>
					) }
					{ queued !== null && (
						<Notice
							status="success"
							onRemove={ () => setQueued( null ) }
						>
							{ sprintf(
								/* translators: %d: delivery ID. */
								__(
									'Test queued as delivery #%d. It is sent when its turn comes, if sending is allowed; queued is not delivered.',
									'webhook-craft'
								),
								queued
							) }
							{ canViewLogs && (
								<>
									{ ' ' }
									<Button
										variant="link"
										onClick={ () =>
											navigate( {
												view: 'delivery',
												id: queued,
											} )
										}
									>
										{ __(
											'Open the delivery',
											'webhook-craft'
										) }
									</Button>
								</>
							) }
						</Notice>
					) }
					<Button
						variant="secondary"
						onClick={ () => setTesting( true ) }
						disabled={
							flow.activeRevision === null || sample === undefined
						}
						accessibleWhenDisabled
					>
						{ __( 'Send test…', 'webhook-craft' ) }
					</Button>
				</div>
			) }
			{ testing &&
				sample !== undefined &&
				flow.activeRevision !== null && (
					<TestConfirm
						flow={ flow }
						sample={ sample }
						onClose={ () => setTesting( false ) }
						onConfirm={ async () => {
							setTesting( false );
							setTestError( null );
							setQueued( null );
							try {
								const answer = await sendTest(
									client,
									flow.id,
									sample
								);
								setQueued( answer.id );
							} catch ( failure ) {
								setTestError( failureMessage( failure ) );
							}
						} }
					/>
				) }
		</aside>
	);
}

function Outcome( { result }: { result: PreviewResult } ) {
	return (
		<div className="webhook-craft-preview-outcome">
			<IssueList issues={ result.errors } status="error" />
			<IssueList issues={ result.warnings } />
			{ result.valid && ! result.matched && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This sample does not pass the conditions, so nothing would be sent for it.',
						'webhook-craft'
					) }
				</Notice>
			) }
			{ result.redacted && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'The payload holds personal data from a real record, so it is hidden. Use a synthetic sample to see it.',
						'webhook-craft'
					) }
				</Notice>
			) }
			{ result.request !== null && (
				<>
					<h3>{ __( 'Request', 'webhook-craft' ) }</h3>
					<table className="widefat striped">
						<tbody>
							<tr>
								<th scope="row">
									{ __(
										'Method and address',
										'webhook-craft'
									) }
								</th>
								<td>
									<code>
										{ result.request.method }{ ' ' }
										{ result.request.urlMasked }
									</code>
								</td>
							</tr>
							<tr>
								<th scope="row">
									{ __( 'Headers', 'webhook-craft' ) }
								</th>
								<td>
									{ result.request.headerNames.length === 0
										? '—'
										: result.request.headerNames.join(
												', '
											) }
								</td>
							</tr>
							<tr>
								<th scope="row">
									{ __( 'Content type', 'webhook-craft' ) }
								</th>
								<td>{ result.request.contentType ?? '—' }</td>
							</tr>
							<tr>
								<th scope="row">
									{ __( 'Authentication', 'webhook-craft' ) }
								</th>
								<td>{ result.request.authentication }</td>
							</tr>
							<tr>
								<th scope="row">
									{ __( 'Timeout', 'webhook-craft' ) }
								</th>
								<td>{ result.request.timeout }s</td>
							</tr>
						</tbody>
					</table>
				</>
			) }
			{ result.payloadJson !== null && (
				<>
					<h3>{ __( 'Payload', 'webhook-craft' ) }</h3>
					<pre className="webhook-craft-code">
						{ formatJsonText( result.payloadJson ) }
					</pre>
				</>
			) }
			{ ( result.trace.length > 0 || result.traceTruncated ) && (
				<details className="webhook-craft-steps">
					<summary>
						{ sprintf(
							/* translators: %d: number of steps. */
							__( 'Evaluation steps (%d)', 'webhook-craft' ),
							result.trace.length
						) }
					</summary>
					<p className="description">
						{ __(
							'Values in between transformers are shown by type only. Personal and secret values are never shown.',
							'webhook-craft'
						) }
					</p>
					<ol>
						{ result.trace.map( ( entry, index ) => (
							<li key={ index }>
								<code>{ entry.pointer || '/' }</code>{ ' ' }
								{ stepLabel( entry ) }
							</li>
						) ) }
					</ol>
					{ result.traceTruncated && (
						<p>
							{ __(
								'Later steps were not recorded: the trace is limited in size.',
								'webhook-craft'
							) }
						</p>
					) }
				</details>
			) }
			{ result.payloadJson === null &&
				result.request?.body !== null &&
				result.request?.body !== undefined && (
					<>
						<h3>{ __( 'Body', 'webhook-craft' ) }</h3>
						<pre className="webhook-craft-code">
							{ result.request.body }
						</pre>
					</>
				) }
		</div>
	);
}

/**
 * Confirms a test send: it is a real request to the published destination (D37).
 *
 * @param props           Props.
 * @param props.flow      Flow.
 * @param props.sample    Chosen sample.
 * @param props.onClose   Closes without sending.
 * @param props.onConfirm Queues the test.
 */
function TestConfirm( {
	flow,
	sample,
	onClose,
	onConfirm,
}: {
	flow: FlowDetail;
	sample: Sample;
	onClose: () => void;
	onConfirm: () => void;
} ) {
	return (
		<Modal
			title={ __( 'Send a test request?', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ sprintf(
					/* translators: 1: destination host, 2: sample name. */
					__(
						'This sends a real request to %1$s, built from the sample "%2$s". The receiver may act on it.',
						'webhook-craft'
					),
					flow.destinationHost ??
						__( 'the published destination', 'webhook-craft' ),
					sample.label
				) }
			</p>
			{ sample.kind === 'record' && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This sample is a real record from this site: its data, including any personal data, is sent to the destination.',
						'webhook-craft'
					) }
				</Notice>
			) }
			<p>
				{ __(
					'One attempt, no retries. If sending is paused or held on this site, the test waits like any delivery.',
					'webhook-craft'
				) }
			</p>
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Cancel', 'webhook-craft' ) }
				</Button>
				<Button variant="primary" onClick={ onConfirm }>
					{ __( 'Send test', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}
