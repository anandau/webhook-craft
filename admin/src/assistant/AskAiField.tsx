/**
 * Ask AI in a payload field's drawer (Phase 7B): the assistant proposes formatting steps for the
 * field, and applying them saves the draft at once, at the lock version the proposal was made
 * from (D102). A draft that changed since is refused.
 */

/**
 * WordPress dependencies
 */
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { Proposal } from '../api/assistant';
import { ApiError } from '../api/client';
import type { Catalog } from '../api/flows';
import { FocusableButton } from '../components/FocusableButton';
import { JsonObject, parseJson, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { codeMessage } from '../messages';
import { nodeType, transformer, typeLabel } from '../editor/scope';
import type { Scope } from '../editor/scope';
import { useSamplePreview } from '../editor/stepValues';
import { AssistantPanel, AssistantRefusal } from './AssistantPanel';
import type { ProposalPreview } from './AssistantPanel';
import { useFieldAssistant } from './context';

/**
 * The proposed steps as a list, or null when the text is not a list.
 *
 * @param proposal Proposal.
 */
export function proposedSteps( proposal: Proposal ): JsonValue[] | null {
	if ( proposal.field === null ) {
		return null;
	}
	try {
		const steps = parseJson( proposal.field.transformsJson );
		return Array.isArray( steps ) ? steps : null;
	} catch {
		return null;
	}
}

/**
 * The field's node with the proposed steps in place of its own.
 *
 * @param node  The field's node.
 * @param steps Proposed steps.
 */
export function withSteps( node: JsonObject, steps: JsonValue[] ): JsonObject {
	return steps.length === 0
		? node.without( 'transforms' )
		: node.with( 'transforms', steps );
}

/**
 * A step's settings as name and exact JSON value, for the review: every option is shown, so a
 * setting the sample does not reveal can still be checked.
 *
 * @param step Step.
 */
export function stepSettings( step: JsonValue ): [ string, string ][] {
	const options = step instanceof JsonObject ? step.get( 'options' ) : null;
	if ( ! ( options instanceof JsonObject ) ) {
		return options === null || options === undefined
			? []
			: [ [ 'options', stringifyJson( options ) ] ];
	}

	return options.entries.map( ( [ key, value ] ) => [
		key,
		stringifyJson( value ),
	] );
}

interface Props {
	/** Index of the payload entry. */
	index: number;
	name: string;
	node: JsonObject;
	catalog: Catalog;
	scope: Scope;
}

export function AskAiField( { index, name, node, catalog, scope }: Props ) {
	const assistant = useFieldAssistant();
	const run = useSamplePreview();
	const [ open, setOpen ] = useState( false );

	const preview = useCallback(
		async ( proposal: Proposal ): Promise< ProposalPreview > => {
			const steps = proposedSteps( proposal );
			if ( steps === null ) {
				return {
					payloadJson: null,
					note: __(
						'The proposal is not a list of formatting steps.',
						'webhook-craft'
					),
				};
			}
			if ( run === null ) {
				return {
					payloadJson: null,
					note: __(
						'This trigger has no sample data.',
						'webhook-craft'
					),
				};
			}
			const result = await run(
				new JsonObject( [
					[ 'kind', 'object' ],
					[
						'entries',
						[
							new JsonObject( [
								[ 'key', 'value' ],
								[ 'value', withSteps( node, steps ) ],
							] ),
						],
					],
				] )
			);
			const failure = result.errors[ 0 ];
			return failure === undefined
				? { payloadJson: result.payloadJson, note: null }
				: {
						payloadJson: null,
						note: codeMessage( failure.code ) ?? failure.code,
					};
		},
		[ node, run ]
	);

	if ( assistant === null ) {
		return null;
	}

	const details = ( proposal: Proposal ) => {
		const steps = proposedSteps( proposal ) ?? [];
		const before = nodeType( node.without( 'transforms' ), scope, catalog );
		const after = nodeType( withSteps( node, steps ), scope, catalog );

		return (
			<section className="webhook-craft-assistant-section">
				<h3>{ __( 'Proposed formatting steps', 'webhook-craft' ) }</h3>
				{ steps.length === 0 ? (
					<p>
						{ __(
							'No formatting steps: the value is sent as it is.',
							'webhook-craft'
						) }
					</p>
				) : (
					<ol>
						{ steps.map( ( step, at ) => {
							const id =
								step instanceof JsonObject
									? step.get( 'id' )
									: undefined;
							const info =
								typeof id === 'string'
									? transformer( catalog, id )
									: null;
							const settings = stepSettings( step );
							return (
								<li key={ at }>
									{ info?.label ??
										( typeof id === 'string'
											? id
											: __(
													'Unknown step',
													'webhook-craft'
												) ) }
									{ settings.length > 0 && (
										<ul className="webhook-craft-assistant-settings">
											{ settings.map(
												( [ key, value ] ) => (
													<li key={ key }>
														<code>{ key }</code>
														{ ': ' }
														<code>{ value }</code>
													</li>
												)
											) }
										</ul>
									) }
								</li>
							);
						} ) }
					</ol>
				) }
				<p>
					{ sprintf(
						/* translators: 1: type the field starts as, 2: type it is sent as. */
						__( 'Takes %1$s, sends %2$s.', 'webhook-craft' ),
						typeLabel( before ),
						typeLabel( after )
					) }
				</p>
			</section>
		);
	};

	const apply = async ( proposal: Proposal ) => {
		const changed = new AssistantRefusal(
			__(
				'The draft changed since this proposal. Close this, reload the flow and ask again.',
				'webhook-craft'
			)
		);
		if (
			assistant.unsaved ||
			proposal.baseLockVersion === null ||
			proposal.baseLockVersion !== assistant.lockVersion
		) {
			throw changed;
		}
		const steps = proposedSteps( proposal );
		if ( steps === null ) {
			throw new AssistantRefusal(
				__(
					'The proposal is not a list of formatting steps.',
					'webhook-craft'
				)
			);
		}
		try {
			// Saved at once, at the lock version the proposal was made from (D102).
			await assistant.applyField(
				index,
				withSteps( node, steps ),
				proposal.baseLockVersion
			);
		} catch ( failure ) {
			if (
				failure instanceof ApiError &&
				failure.code === 'webhook_craft_flow_conflict'
			) {
				throw changed;
			}
			throw failure;
		}
		setOpen( false );
	};

	return (
		<div className="webhook-craft-ask-ai">
			<FocusableButton
				variant="secondary"
				size="small"
				disabled={ assistant.unsaved }
				aria-describedby={
					assistant.unsaved
						? `webhook-craft-ask-ai-${ index }-note`
						: undefined
				}
				onClick={ () => setOpen( true ) }
			>
				{ __( 'Ask AI to format this field', 'webhook-craft' ) }
			</FocusableButton>
			{ assistant.unsaved && (
				<p
					id={ `webhook-craft-ask-ai-${ index }-note` }
					className="description"
				>
					{ __(
						'Save the draft first: the assistant works on the saved draft.',
						'webhook-craft'
					) }
				</p>
			) }
			{ open && (
				<AssistantPanel
					client={ assistant.client }
					title={ sprintf(
						/* translators: %s: field name. */
						__( 'Format %s with AI', 'webhook-craft' ),
						name
					) }
					intro={ __(
						'Describe how this field’s value should be sent. The assistant proposes formatting steps for you to review.',
						'webhook-craft'
					) }
					placeholder={ __(
						'For example: remove spaces at both ends and write it in capitals.',
						'webhook-craft'
					) }
					providers={ assistant.providers }
					request={ {
						target: 'field_chain',
						flowId: assistant.flowId,
						lockVersion: assistant.lockVersion,
						path: `/payload/entries/${ index }/value`,
					} }
					preview={ preview }
					details={ details }
					applyLabel={ __(
						'Use these steps and save the draft',
						'webhook-craft'
					) }
					onApply={ apply }
					onClose={ () => setOpen( false ) }
				/>
			) }
		</div>
	);
}
