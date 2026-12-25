/**
 * The editor's version dialogs: review the unpublished edits, view a published revision
 * read-only, browse the revisions, and confirm discarding the edits. They read only; the
 * editor does the writing.
 */

/**
 * WordPress dependencies
 */
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import { getRevision, listRevisions } from '../api/flows';
import type { Catalog, RevisionInfo } from '../api/flows';
import { JsonObject, stringifyJson } from '../json/strict';
import { timeLabel } from '../labels';
import { failureMessage } from '../messages';
import { readDefinition, TABS } from './model';
import { definitionChanges, sectionSummaries, sectionTitle } from './sections';
import type { Change } from './sections';

/**
 * A published revision's definition as a tree, loaded once per flow and revision.
 *
 * @param client   Client.
 * @param flow     Flow ID.
 * @param revision Revision ID; null loads nothing.
 */
function useRevision(
	client: Client,
	flow: number,
	revision: number | null
): {
	info: RevisionInfo | null;
	root: JsonObject | null;
	error: string | null;
} {
	const [ state, setState ] = useState< {
		info: RevisionInfo | null;
		root: JsonObject | null;
		error: string | null;
	} >( { info: null, root: null, error: null } );

	useEffect( () => {
		if ( revision === null ) {
			return undefined;
		}

		let current = true;
		setState( { info: null, root: null, error: null } );
		getRevision( client, flow, revision ).then(
			( loaded ) => {
				if ( ! current ) {
					return;
				}
				const root =
					loaded.definition === null
						? null
						: readDefinition( loaded.definition );
				setState( {
					info: loaded,
					root,
					error:
						root === null
							? __(
									'This revision cannot be shown here.',
									'webhook-craft'
								)
							: null,
				} );
			},
			( failure ) => {
				if ( current ) {
					setState( {
						info: null,
						root: null,
						error: failureMessage( failure ),
					} );
				}
			}
		);

		return () => {
			current = false;
		};
	}, [ client, flow, revision ] );

	return state;
}

/**
 * A definition, read-only: each section's summary, with its settings folded below it.
 *
 * @param props         Props.
 * @param props.root    Definition.
 * @param props.catalog Catalog.
 */
export function ReadOnlyDefinition( {
	root,
	catalog,
}: {
	root: JsonObject;
	catalog: Catalog;
} ) {
	const summaries = sectionSummaries( root, catalog );

	return (
		<dl className="webhook-craft-readonly">
			{ TABS.map( ( section ) => (
				<div key={ section } className="webhook-craft-readonly-section">
					<dt>{ sectionTitle( section ) }</dt>
					<dd>
						{ summaries[ section ] }
						<details>
							<summary>
								{ __( 'Settings', 'webhook-craft' ) }
							</summary>
							<pre className="webhook-craft-code">
								{ stringifyJson(
									root.get( section ) ?? null,
									2
								) }
							</pre>
						</details>
					</dd>
				</div>
			) ) }
		</dl>
	);
}

/**
 * A published revision, read-only.
 *
 * @param props          Props.
 * @param props.client   Client.
 * @param props.catalog  Catalog.
 * @param props.flow     Flow ID.
 * @param props.revision Revision ID.
 * @param props.onClose  Closes the dialog.
 */
export function RevisionView( {
	client,
	catalog,
	flow,
	revision,
	onClose,
}: {
	client: Client;
	catalog: Catalog;
	flow: number;
	revision: number;
	onClose: () => void;
} ) {
	const { info, root, error } = useRevision( client, flow, revision );

	let title: string = __( 'Revision', 'webhook-craft' );
	if ( info !== null ) {
		title = info.active
			? sprintf(
					/* translators: %d: revision number. */
					__( 'Live version (revision %d)', 'webhook-craft' ),
					info.revisionNo
				)
			: sprintf(
					/* translators: %d: revision number. */
					__( 'Revision %d', 'webhook-craft' ),
					info.revisionNo
				);
	}

	return (
		<Modal
			className="webhook-craft-modal webhook-craft-version-modal"
			title={ title }
			onRequestClose={ onClose }
		>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ error === null && ( info === null || root === null ) && (
				<Spinner />
			) }
			{ info !== null && root !== null && (
				<>
					<p className="description">
						{ info.active
							? __(
									'What the flow sends with now. Read-only: edits are made in the draft.',
									'webhook-craft'
								)
							: __(
									'An earlier published version. Read-only.',
									'webhook-craft'
								) }
						{ info.createdAt !== null &&
							' ' +
								sprintf(
									/* translators: %s: date and time. */
									__( 'Published %s.', 'webhook-craft' ),
									timeLabel( info.createdAt )
								) }
					</p>
					<ReadOnlyDefinition root={ root } catalog={ catalog } />
				</>
			) }
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Close', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The flow's published revisions, newest first, each viewable read-only.
 *
 * @param props         Props.
 * @param props.client  Client.
 * @param props.flow    Flow ID.
 * @param props.onView  Opens one revision.
 * @param props.onClose Closes the panel.
 */
export function RevisionsPanel( {
	client,
	flow,
	onView,
	onClose,
}: {
	client: Client;
	flow: number;
	onView: ( revision: number ) => void;
	onClose: () => void;
} ) {
	const [ items, setItems ] = useState< RevisionInfo[] | null >( null );
	const [ total, setTotal ] = useState( 0 );
	const [ error, setError ] = useState< string | null >( null );

	useEffect( () => {
		let current = true;
		listRevisions( client, flow, 1, 50 ).then(
			( page ) => {
				if ( current ) {
					setItems( page.items );
					setTotal( page.total );
				}
			},
			( failure ) => {
				if ( current ) {
					setError( failureMessage( failure ) );
				}
			}
		);

		return () => {
			current = false;
		};
	}, [ client, flow ] );

	return (
		<Modal
			className="webhook-craft-modal webhook-craft-revisions"
			title={ __( 'Revisions', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p className="description">
				{ __(
					'Each publish makes a revision. They never change; viewing one changes nothing.',
					'webhook-craft'
				) }
			</p>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ error === null && items === null && <Spinner /> }
			{ items !== null && (
				<ul className="webhook-craft-revision-list">
					{ items.map( ( item ) => (
						<li key={ item.id }>
							<span>
								<strong>
									{ sprintf(
										/* translators: %d: revision number. */
										__( 'Revision %d', 'webhook-craft' ),
										item.revisionNo
									) }
								</strong>
								{ item.active && (
									<span className="webhook-craft-badge is-on">
										{ __( 'Live', 'webhook-craft' ) }
									</span>
								) }
								{ item.createdAt !== null && (
									<span className="webhook-craft-muted">
										{ timeLabel( item.createdAt ) }
									</span>
								) }
							</span>
							<Button
								variant="link"
								onClick={ () => onView( item.id ) }
							>
								{ __( 'View', 'webhook-craft' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
			{ items !== null && total > items.length && (
				<p className="description">
					{ sprintf(
						/* translators: 1: revisions shown, 2: all revisions. */
						__(
							'Showing the newest %1$d of %2$d revisions.',
							'webhook-craft'
						),
						items.length,
						total
					) }
				</p>
			) }
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Close', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The changes, grouped under their section.
 *
 * @param props         Props.
 * @param props.changes Changes.
 */
export function ChangeList( { changes }: { changes: readonly Change[] } ) {
	const sections = [ ...TABS, 'other' as const ].filter( ( section ) =>
		changes.some( ( change ) => change.section === section )
	);

	return (
		<dl className="webhook-craft-changes">
			{ sections.map( ( section ) => (
				<div key={ section }>
					<dt>
						{ section === 'other'
							? __( 'Other', 'webhook-craft' )
							: sectionTitle( section ) }
					</dt>
					{ changes
						.filter( ( change ) => change.section === section )
						.map( ( change, index ) => (
							<dd key={ index }>{ change.text }</dd>
						) ) }
				</div>
			) ) }
		</dl>
	);
}

/**
 * What publishing would change, against the published revision, before it is confirmed.
 *
 * @param props            Props.
 * @param props.client     Client.
 * @param props.catalog    Catalog.
 * @param props.flow       Flow ID.
 * @param props.live       Published revision ID.
 * @param props.draft      The saved draft.
 * @param props.enabled    Whether the flow sends now.
 * @param props.canPublish Whether the draft can be published now.
 * @param props.busy       A publish is running.
 * @param props.onPublish  Publishes.
 * @param props.onClose    Closes, keeping the draft.
 */
export function ReviewEdits( {
	client,
	catalog,
	flow,
	live,
	draft,
	enabled,
	canPublish,
	busy,
	onPublish,
	onClose,
}: {
	client: Client;
	catalog: Catalog;
	flow: number;
	live: number;
	draft: JsonObject;
	enabled: boolean;
	canPublish: boolean;
	busy: boolean;
	onPublish: () => void;
	onClose: () => void;
} ) {
	const { root, error } = useRevision( client, flow, live );
	const changes =
		root === null ? null : definitionChanges( root, draft, catalog );

	return (
		<Modal
			className="webhook-craft-modal webhook-craft-version-modal"
			title={ __( 'Review edits', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			{ error !== null && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ error === null && changes === null && <Spinner /> }
			{ changes !== null && changes.length === 0 && (
				<p>
					{ __(
						'The draft is the same as the live version.',
						'webhook-craft'
					) }
				</p>
			) }
			{ changes !== null && changes.length > 0 && (
				<>
					<p>
						{ __(
							'Changes since the live version:',
							'webhook-craft'
						) }
					</p>
					<ChangeList changes={ changes } />
					<p className="description">
						{ enabled
							? __(
									'This flow is sending: once published, the next event is sent with these changes.',
									'webhook-craft'
								)
							: __(
									'This flow is not sending. Publishing does not turn it on.',
									'webhook-craft'
								) }
					</p>
				</>
			) }
			<div className="webhook-craft-modal-actions">
				{ canPublish && changes !== null && changes.length > 0 && (
					<Button
						variant="primary"
						onClick={ onPublish }
						isBusy={ busy }
						disabled={ busy }
					>
						{ __( 'Publish changes', 'webhook-craft' ) }
					</Button>
				) }
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Keep editing', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Confirms dropping the unpublished edits.
 *
 * @param props           Props.
 * @param props.busy      Discarding.
 * @param props.onDiscard Discards.
 * @param props.onClose   Keeps the edits.
 */
export function DiscardConfirm( {
	busy,
	onDiscard,
	onClose,
}: {
	busy: boolean;
	onDiscard: () => void;
	onClose: () => void;
} ) {
	return (
		<Modal
			className="webhook-craft-modal"
			title={ __( 'Discard unpublished edits?', 'webhook-craft' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'The draft goes back to the live version. Saved and unsaved edits are lost. The flow keeps sending the live version.',
					'webhook-craft'
				) }
			</p>
			<div className="webhook-craft-modal-actions">
				<Button
					variant="primary"
					isDestructive
					onClick={ onDiscard }
					isBusy={ busy }
					disabled={ busy }
				>
					{ __( 'Discard edits', 'webhook-craft' ) }
				</Button>
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Keep editing', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}
