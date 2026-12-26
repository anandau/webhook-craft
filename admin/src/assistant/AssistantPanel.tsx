/**
 * The AI assistant's panel (Phase 7B): the administrator describes what they want, the site asks
 * its AI provider for a proposal, and the panel shows it for review. Nothing is saved until the
 * administrator applies it, and applying only writes a draft: publishing, switching on, test
 * sends, destinations and credentials stay manual.
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	Modal,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import { MAX_REQUEST_CHARS, propose } from '../api/assistant';
import type { Proposal, ProposalRequest } from '../api/assistant';
import type { Client } from '../api/client';
import { FocusableButton } from '../components/FocusableButton';
import { issueLocation } from '../components/IssueList';
import { formatJsonText } from '../json/strict';
import { codeMessage, failureMessage } from '../messages';

/**
 * Applying was refused before anything was saved, with a message for the administrator, such
 * as when the draft changed since the proposal.
 */
export class AssistantRefusal extends Error {
	constructor( message: string ) {
		super( message );
		this.name = 'AssistantRefusal';
	}
}

/** What a sample preview of a proposal shows. */
export interface ProposalPreview {
	/** The JSON sent for the sample, or null when the preview stopped. */
	payloadJson: string | null;
	/** Why the preview stopped, or a note about it. */
	note: string | null;
}

export interface AssistantPanelProps {
	client: Client;
	title: string;
	/** What can be asked for, shown above the request field. */
	intro: string;
	/** Example request shown in the empty field. */
	placeholder: string;
	/** The providers set up under Settings › Connectors, for the disclosure. */
	providers: { id: string; name: string }[];
	/** The proposal's target, flow and lock version; the text comes from the field. */
	request: Omit< ProposalRequest, 'text' >;
	/** Previews a proposal on made-up sample data; never sends a webhook. */
	preview: ( proposal: Proposal ) => Promise< ProposalPreview >;
	/** Extra review content for this kind of proposal, such as the formatting steps. */
	details?: ( proposal: Proposal ) => ReactNode;
	/** Extra fields beside Apply, such as the new flow's name. */
	applyFields?: ReactNode;
	applyLabel: string;
	/** Whether Apply can be pressed besides having a proposal, such as a name being typed. */
	canApply?: boolean;
	/** Applies the proposal; a rejection shows its message and keeps the panel open. */
	onApply: ( proposal: Proposal ) => Promise< void > | void;
	onClose: () => void;
}

/**
 * The disclosure shown before a request is sent: what goes to the provider and that it may
 * charge (D95).
 *
 * @param providers Providers set up on the site.
 */
export function disclosure( providers: { name: string }[] ): string {
	const names = providers.map( ( provider ) => provider.name ).join( ', ' );
	return names === ''
		? __(
				'Your description, the list of available fields and formatters, and the flow’s draft without its destination, web addresses or emails are sent to your AI provider, which may charge for it. The plugin adds no orders, customers, deliveries or credentials, so do not type personal data or secrets into your description or the payload.',
				'webhook-craft'
			)
		: sprintf(
				/* translators: %s: AI provider names, such as "Anthropic". */
				__(
					'Your description, the list of available fields and formatters, and the flow’s draft without its destination, web addresses or emails are sent to %s, which may charge for it. The plugin adds no orders, customers, deliveries or credentials, so do not type personal data or secrets into your description or the payload.',
					'webhook-craft'
				),
				names
			);
}

/**
 * A short description of one change in words.
 *
 * @param op      Operation.
 * @param pointer Where.
 */
function changeText( op: string, pointer: string ): string {
	const where = issueLocation( pointer ) || pointer;
	switch ( op ) {
		case 'add':
			/* translators: %s: where in the flow, such as "Payload → entry 3". */
			return sprintf( __( 'Added: %s', 'webhook-craft' ), where );
		case 'remove':
			/* translators: %s: where in the flow, such as "Payload → entry 3". */
			return sprintf( __( 'Removed: %s', 'webhook-craft' ), where );
		default:
			/* translators: %s: where in the flow, such as "Payload → entry 3". */
			return sprintf( __( 'Changed: %s', 'webhook-craft' ), where );
	}
}

/**
 * A message for an issue or warning, with where it is.
 *
 * @param code    Stable code.
 * @param pointer Where, or an empty pointer for the flow as a whole.
 */
function detailText( code: string, pointer: string ): string {
	const message = codeMessage( code ) ?? code;
	const where = issueLocation( pointer );
	return where === ''
		? message
		: sprintf(
				/* translators: 1: where in the flow, 2: the problem. */
				__( '%1$s: %2$s', 'webhook-craft' ),
				where,
				message
			);
}

/**
 * A titled list, left out when empty.
 *
 * @param props       Props.
 * @param props.title Heading.
 * @param props.items Items.
 */
function Section( { title, items }: { title: string; items: string[] } ) {
	if ( items.length === 0 ) {
		return null;
	}

	return (
		<section className="webhook-craft-assistant-section">
			<h3>{ title }</h3>
			<ul>
				{ items.map( ( item, index ) => (
					<li key={ index }>{ item }</li>
				) ) }
			</ul>
		</section>
	);
}

/**
 * The sample preview of a proposal, run once when the review opens.
 *
 * @param props          Props.
 * @param props.proposal Proposal.
 * @param props.preview  Preview function.
 */
function SamplePreview( {
	proposal,
	preview,
}: {
	proposal: Proposal;
	preview: AssistantPanelProps[ 'preview' ];
} ) {
	const [ result, setResult ] = useState< ProposalPreview | null >( null );

	useEffect( () => {
		let current = true;
		setResult( null );
		preview( proposal ).then(
			( next ) => {
				if ( current ) {
					setResult( next );
				}
			},
			( error ) => {
				if ( current ) {
					setResult( {
						payloadJson: null,
						note: failureMessage( error ),
					} );
				}
			}
		);

		return () => {
			current = false;
		};
	}, [ proposal, preview ] );

	return (
		<section className="webhook-craft-assistant-section" aria-live="polite">
			<h3>{ __( 'Preview with sample data', 'webhook-craft' ) }</h3>
			{ result === null && <Spinner /> }
			{ result !== null && result.note !== null && (
				<p>{ result.note }</p>
			) }
			{ result !== null && result.payloadJson !== null && (
				<pre
					className="webhook-craft-code"
					role="region"
					aria-label={ __( 'Sample payload', 'webhook-craft' ) }
					tabIndex={ 0 }
				>
					{ formatJsonText( result.payloadJson ) }
				</pre>
			) }
			<p className="description">
				{ __(
					'Made-up sample data only. Nothing is sent.',
					'webhook-craft'
				) }
			</p>
		</section>
	);
}

export function AssistantPanel( {
	client,
	title,
	intro,
	placeholder,
	providers,
	request,
	preview,
	details,
	applyFields,
	applyLabel,
	canApply = true,
	onApply,
	onClose,
}: AssistantPanelProps ) {
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState< 'propose' | 'apply' | null >( null );
	const [ error, setError ] = useState< string | null >( null );
	const [ proposal, setProposal ] = useState< Proposal | null >( null );
	// A request answered after the panel closed or was asked again is ignored.
	const asked = useRef( 0 );

	useEffect(
		() => () => {
			asked.current += 1;
		},
		[]
	);

	const trimmed = text.trim();
	const length = Array.from( text ).length;
	const tooLong = length > MAX_REQUEST_CHARS;

	const ask = () => {
		if ( trimmed === '' || tooLong || busy !== null ) {
			return;
		}
		const ticket = ++asked.current;
		setBusy( 'propose' );
		setError( null );
		propose( client, { ...request, text: trimmed } ).then(
			( answer ) => {
				if ( ticket === asked.current ) {
					setBusy( null );
					setProposal( answer );
				}
			},
			( failure ) => {
				if ( ticket === asked.current ) {
					setBusy( null );
					setError( failureMessage( failure ) );
				}
			}
		);
	};

	const apply = async () => {
		if (
			proposal === null ||
			busy !== null ||
			! canApply ||
			proposal.candidateJson === ''
		) {
			return;
		}
		setBusy( 'apply' );
		setError( null );
		try {
			await onApply( proposal );
		} catch ( failure ) {
			setError(
				failure instanceof AssistantRefusal
					? failure.message
					: failureMessage( failure )
			);
			setBusy( null );
			return;
		}
		setBusy( null );
	};

	const warnings = proposal?.warnings ?? [];
	const issues = proposal?.issues ?? [];

	return (
		<Modal
			title={ title }
			className="webhook-craft-modal webhook-craft-assistant"
			onRequestClose={ () => {
				if ( busy !== 'apply' ) {
					onClose();
				}
			} }
		>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ proposal === null ? (
				<>
					<p>{ intro }</p>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'What do you want?', 'webhook-craft' ) }
						placeholder={ placeholder }
						value={ text }
						rows={ 4 }
						disabled={ busy !== null }
						onChange={ setText }
						help={ sprintf(
							/* translators: 1: characters typed, 2: maximum. */
							__( '%1$d of %2$d characters', 'webhook-craft' ),
							length,
							MAX_REQUEST_CHARS
						) }
					/>
					{ tooLong && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The description is too long. Shorten it to send it.',
								'webhook-craft'
							) }
						</Notice>
					) }
					<p className="description">{ disclosure( providers ) }</p>
					<div className="webhook-craft-modal-actions">
						<Button variant="tertiary" onClick={ onClose }>
							{ __( 'Cancel', 'webhook-craft' ) }
						</Button>
						<FocusableButton
							variant="primary"
							isBusy={ busy === 'propose' }
							disabled={
								trimmed === '' || tooLong || busy !== null
							}
							onClick={ ask }
						>
							{ busy === 'propose'
								? __( 'Asking…', 'webhook-craft' )
								: __( 'Propose', 'webhook-craft' ) }
						</FocusableButton>
					</div>
				</>
			) : (
				<>
					<p className="webhook-craft-assistant-source">
						{ sprintf(
							/* translators: 1: AI provider name, 2: model ID. */
							__(
								'Proposed by %1$s (%2$s). Review it before applying: it may be wrong.',
								'webhook-craft'
							),
							proposal.provider.name || proposal.provider.id,
							proposal.model
						) }
					</p>
					{ details?.( proposal ) }
					<Section
						title={ __( 'Still to do', 'webhook-craft' ) }
						items={ proposal.unresolved }
					/>
					<Section
						title={ __( 'Assumptions', 'webhook-craft' ) }
						items={ proposal.assumptions }
					/>
					<Section
						title={ __(
							'Removed from the proposal',
							'webhook-craft'
						) }
						items={ warnings.map( ( warning ) =>
							detailText( warning.code, warning.pointer )
						) }
					/>
					<Section
						title={ sprintf(
							/* translators: %d: number of problems. */
							_n(
								'%d problem to fix before publishing',
								'%d problems to fix before publishing',
								issues.length,
								'webhook-craft'
							),
							issues.length
						) }
						items={ issues.map( ( issue ) =>
							detailText( issue.code, issue.pointer )
						) }
					/>
					{ proposal.diff !== null && (
						<Section
							title={ __(
								'Changes to the current draft',
								'webhook-craft'
							) }
							items={ [
								...proposal.diff.operations.map(
									( operation ) =>
										changeText(
											operation.op,
											operation.pointer
										)
								),
								...( proposal.diff.truncated
									? [
											__(
												'More changes are not listed.',
												'webhook-craft'
											),
										]
									: [] ),
							] }
						/>
					) }
					<SamplePreview proposal={ proposal } preview={ preview } />
					{ applyFields }
					<p className="description">
						{ __(
							'Applying saves a draft only. Publishing, switching on, test sends, the destination and credentials stay with you.',
							'webhook-craft'
						) }
					</p>
					<div className="webhook-craft-modal-actions">
						<Button
							variant="tertiary"
							disabled={ busy !== null }
							onClick={ () => {
								setProposal( null );
								setError( null );
							} }
						>
							{ __( 'Ask again', 'webhook-craft' ) }
						</Button>
						<FocusableButton
							variant="primary"
							isBusy={ busy === 'apply' }
							disabled={
								busy !== null ||
								! canApply ||
								proposal.candidateJson === ''
							}
							onClick={ apply }
						>
							{ applyLabel }
						</FocusableButton>
					</div>
				</>
			) }
		</Modal>
	);
}
