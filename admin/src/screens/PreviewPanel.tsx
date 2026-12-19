/**
 * WordPress dependencies
 */
import { Button, Notice, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { listSamples, preview } from '../api/flows';
import type { FlowDetail, PreviewResult, Sample } from '../api/flows';
import { IssueList } from '../components/IssueList';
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
 * @param props           Props.
 * @param props.client
 * @param props.flow
 * @param props.triggerId
 * @param props.unsaved
 * @param props.blocked
 * @param props.onClose
 */
export function PreviewPanel( {
	client,
	flow,
	triggerId,
	unsaved,
	blocked = false,
	onClose,
}: Props ) {
	const [ samples, setSamples ] = useState< Sample[] | null >( null );
	const [ chosen, setChosen ] = useState( '' );
	const [ result, setResult ] = useState< PreviewResult | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ running, setRunning ] = useState( false );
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
