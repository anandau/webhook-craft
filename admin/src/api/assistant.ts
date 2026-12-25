/**
 * The AI assistant's proposal route (ADR-0032). A proposal is only a suggestion: asking for one
 * never writes a flow, and applying it is a separate, normal save by the administrator.
 */

/**
 * Internal dependencies
 */
import type { Client, ErrorDetail } from './client';
import { bool, list, nint, obj, str } from './parse';

export type ProposalTarget = 'new_flow' | 'existing_draft' | 'field_chain';

export interface ProposalRequest {
	text: string;
	target: ProposalTarget;
	/** The flow and the lock version read, for an existing draft or a field chain. */
	flowId?: number;
	lockVersion?: number;
	/** JSON Pointer of the field's value node, for a field chain. */
	path?: string;
}

export interface DiffOperation {
	op: 'add' | 'remove' | 'change';
	pointer: string;
}

export interface Proposal {
	target: ProposalTarget;
	flowId: number | null;
	/** The lock version the proposal was made from; applying it needs the same one. */
	baseLockVersion: number | null;
	/** The proposed definition as JSON text, without destination. */
	candidateJson: string;
	destinationConfigured: boolean;
	assumptions: string[];
	unresolved: string[];
	/** What was removed from the model's answer, such as a destination or an address. */
	warnings: ErrorDetail[];
	/** Validation issues of the proposed definition, as for manual input. */
	issues: ErrorDetail[];
	/** Changes against the current draft; null for a new flow. */
	diff: { operations: DiffOperation[]; truncated: boolean } | null;
	/** For a field chain: where it goes and the steps, as JSON text. */
	field: { path: string; transformsJson: string } | null;
	provider: { id: string; name: string };
	model: string;
}

/** Maximum request length, in characters, as the route accepts it. */
export const MAX_REQUEST_CHARS = 2000;

const TARGETS: readonly ProposalTarget[] = [
	'new_flow',
	'existing_draft',
	'field_chain',
];

const OPERATIONS: readonly DiffOperation[ 'op' ][] = [
	'add',
	'remove',
	'change',
];

function strings( raw: unknown ): string[] {
	return list( raw ).filter(
		( item ): item is string => typeof item === 'string'
	);
}

function details( raw: unknown ): ErrorDetail[] {
	return list( raw ).flatMap( ( item ): ErrorDetail[] => {
		const detail = obj( item );
		return typeof detail.code === 'string'
			? [ { code: detail.code, pointer: str( detail.pointer ) } ]
			: [];
	} );
}

/**
 * Reads a proposal answer. Anything unexpected reads as empty, never as something applied:
 * a proposal without candidate text cannot be applied.
 *
 * @param raw Answer.
 */
export function parseProposal( raw: unknown ): Proposal {
	const data = obj( raw );
	const target = TARGETS.find( ( known ) => known === data.target );
	const diff =
		data.diff === null || data.diff === undefined ? null : obj( data.diff );
	const field =
		data.field === null || data.field === undefined
			? null
			: obj( data.field );
	const provider = obj( data.provider );

	return {
		target: target ?? 'new_flow',
		flowId: nint( data.flow_id ),
		baseLockVersion: nint( data.base_lock_version ),
		candidateJson: str( data.candidate_json ),
		destinationConfigured: bool( data.destination_configured ),
		assumptions: strings( data.assumptions ),
		unresolved: strings( data.unresolved ),
		warnings: details( data.warnings ),
		issues: details( data.issues ),
		diff:
			diff === null
				? null
				: {
						operations: list( diff.operations ).flatMap(
							( item ): DiffOperation[] => {
								const operation = obj( item );
								const op = OPERATIONS.find(
									( known ) => known === operation.op
								);
								return op === undefined ||
									typeof operation.pointer !== 'string'
									? []
									: [ { op, pointer: operation.pointer } ];
							}
						),
						truncated: bool( diff.truncated ),
					},
		field:
			field === null
				? null
				: {
						path: str( field.path ),
						transformsJson: str( field.transforms_json ),
					},
		provider: { id: str( provider.id ), name: str( provider.name ) },
		model: str( data.model ),
	};
}

/**
 * Asks the AI assistant for a proposal. Sends the request to the site, which sends it to the
 * site's AI provider; nothing is saved.
 *
 * @param client  Client.
 * @param request What to propose.
 */
export async function propose(
	client: Client,
	request: ProposalRequest
): Promise< Proposal > {
	const body: Record< string, unknown > = {
		text: request.text,
		target: request.target,
	};
	if ( request.flowId !== undefined ) {
		body.flow_id = request.flowId;
	}
	if ( request.lockVersion !== undefined ) {
		body.lock_version = request.lockVersion;
	}
	if ( request.path !== undefined ) {
		body.path = request.path;
	}

	return parseProposal(
		( await client.send( 'POST', 'ai/proposals', body ) ).data
	);
}
