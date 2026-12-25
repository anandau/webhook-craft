/**
 * Create with AI (Phase 7B): describe a flow, review the proposal, and create it as a disabled
 * draft. The destination starts empty, for the administrator to enter.
 */

/**
 * WordPress dependencies
 */
import { TextControl } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Proposal } from '../api/assistant';
import type { Client } from '../api/client';
import { createFlow, preview } from '../api/flows';
import type { Catalog } from '../api/flows';
import { JsonObject, stringifyJson } from '../json/strict';
import { codeMessage } from '../messages';
import { readDefinition, starterDefinition, text } from '../editor/model';
import { payloadPreviewDefinition } from '../editor/wizard';
import { navigate } from '../router';
import { AssistantPanel } from './AssistantPanel';
import type { ProposalPreview } from './AssistantPanel';

const NAME_MAX = 191;

/**
 * The definition a new flow starts with: the proposal, with the starting destination (an empty
 * address) when the proposal has none. Null when the proposal is not a definition object.
 *
 * @param proposal Proposal.
 * @param catalog  Catalog.
 */
export function newFlowDefinition(
	proposal: Proposal,
	catalog: Catalog
): JsonObject | null {
	const candidate = readDefinition( proposal.candidateJson );
	if ( candidate === null ) {
		return null;
	}
	if ( candidate.get( 'destination' ) instanceof JsonObject ) {
		return candidate;
	}

	return candidate.with(
		'destination',
		starterDefinition( catalog ).get( 'destination' ) ?? new JsonObject()
	);
}

/**
 * Previews a definition's payload on its trigger's first made-up sample; never sends.
 *
 * @param client     Client.
 * @param catalog    Catalog.
 * @param definition Definition.
 */
export async function previewDefinition(
	client: Client,
	catalog: Catalog,
	definition: JsonObject
): Promise< ProposalPreview > {
	const trigger = text( definition, '/trigger/id' );
	const sample = Object.keys( catalog.samples[ trigger ] ?? {} )[ 0 ];
	if ( sample === undefined ) {
		return {
			payloadJson: null,
			note: __( 'This trigger has no sample data.', 'webhook-craft' ),
		};
	}

	const result = await preview(
		client,
		{ definition: stringifyJson( payloadPreviewDefinition( definition ) ) },
		{ kind: 'synthetic', id: sample, label: '' }
	);
	const failure = result.errors[ 0 ];
	if ( failure !== undefined ) {
		return {
			payloadJson: null,
			note: codeMessage( failure.code ) ?? failure.code,
		};
	}

	return { payloadJson: result.payloadJson, note: null };
}

export function CreateWithAi( {
	client,
	catalog,
	providers,
	onClose,
}: {
	client: Client;
	catalog: Catalog;
	providers: { id: string; name: string }[];
	onClose: () => void;
} ) {
	const [ name, setName ] = useState( '' );

	const previewProposal = useCallback(
		async ( proposal: Proposal ): Promise< ProposalPreview > => {
			const definition = newFlowDefinition( proposal, catalog );
			return definition === null
				? {
						payloadJson: null,
						note: __(
							'The proposal is not a flow definition.',
							'webhook-craft'
						),
					}
				: previewDefinition( client, catalog, definition );
		},
		[ client, catalog ]
	);

	const apply = async ( proposal: Proposal ) => {
		const definition = newFlowDefinition( proposal, catalog );
		if ( definition === null ) {
			return;
		}
		const trigger = text( definition, '/trigger/id' );
		const label = catalog.triggers.find(
			( item ) => item.id === trigger
		)?.label;
		const chosen =
			name.trim() !== ''
				? name.trim()
				: ( label ?? __( 'Flow created with AI', 'webhook-craft' ) );
		const created = await createFlow(
			client,
			Array.from( chosen ).slice( 0, NAME_MAX ).join( '' ),
			stringifyJson( definition )
		);
		navigate( { view: 'flow', id: created.id } );
	};

	return (
		<AssistantPanel
			client={ client }
			title={ __( 'Create a flow with AI', 'webhook-craft' ) }
			intro={ __(
				'Describe when the flow should send and what it should send. The assistant proposes a flow for you to review; it never sets the destination, publishes or switches anything on.',
				'webhook-craft'
			) }
			placeholder={ __(
				'For example: when a WooCommerce order is paid, send the order number, total and the customer’s email.',
				'webhook-craft'
			) }
			providers={ providers }
			request={ { target: 'new_flow' } }
			preview={ previewProposal }
			applyFields={
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Flow name', 'webhook-craft' ) }
					help={ __(
						'Leave empty to use the trigger’s name.',
						'webhook-craft'
					) }
					maxLength={ NAME_MAX }
					value={ name }
					onChange={ setName }
				/>
			}
			applyLabel={ __( 'Create draft flow', 'webhook-craft' ) }
			onApply={ apply }
			onClose={ onClose }
		/>
	);
}
