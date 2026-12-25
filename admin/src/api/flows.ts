/**
 * Flow, catalog and preview routes (ADR-0019, ADR-0021 §7), with defensive parsing: a
 * response is untrusted input, and a malformed member becomes a safe default.
 */

/**
 * Internal dependencies
 */
import type { Client, ErrorDetail } from './client';
import { int, list, nint, nstr, obj, str } from './parse';
import type { Data } from './parse';

export interface RevisionSummary {
	id: number;
	revisionNo: number;
	triggerId: string;
	createdAt: string | null;
}

export interface FlowSummary {
	id: number;
	name: string;
	enabled: boolean;
	hasDraft: boolean;
	lockVersion: number;
	updatedAt: string | null;
	activeRevision: RevisionSummary | null;
	destinationHost: string | null;
	/** Recent live delivery counts by state; null when unknown. */
	deliveries: {
		days: number;
		counts: Record< string, number >;
		lastAt: string | null;
		/** The newest live delivery, whatever its age; null when there is none. */
		last: LastDelivery | null;
	} | null;
}

export interface LastDelivery {
	status: string;
	httpStatus: number | null;
	at: string | null;
}

export interface FlowDetail extends FlowSummary {
	definition: string | null;
	definitionSource: 'draft' | 'active' | 'none';
	issues: ErrorDetail[];
	/** The saved draft is exactly the published revision: nothing new to publish. */
	draftPublished: boolean;
}

/** Views of the flows list, besides all flows (the server's `view` parameter). */
export type FlowView = 'enabled' | 'disabled' | 'failing' | 'unpublished';

/** How many flows each view holds; search and filters do not apply. */
export interface FlowViewCounts {
	all: number;
	enabled: number;
	disabled: number;
	failing: number;
	unpublished: number;
}

export interface FlowPage {
	items: FlowSummary[];
	total: number;
	totalPages: number;
	/** Null when the server could not count them. */
	views: FlowViewCounts | null;
}

function lastDelivery( raw: unknown ): LastDelivery | null {
	const data = obj( raw );
	if ( typeof data.status !== 'string' ) {
		return null;
	}

	return {
		status: data.status,
		httpStatus: nint( data.http_status ),
		at: nstr( data.at ),
	};
}

function viewCounts( raw: unknown ): FlowViewCounts | null {
	if ( raw === null || typeof raw !== 'object' ) {
		return null;
	}

	const data = obj( raw );
	return {
		all: int( data.all ),
		enabled: int( data.enabled ),
		disabled: int( data.disabled ),
		failing: int( data.failing ),
		unpublished: int( data.unpublished ),
	};
}

function revision( raw: unknown ): RevisionSummary | null {
	const data = obj( raw );
	if ( typeof data.id !== 'number' ) {
		return null;
	}

	return {
		id: int( data.id ),
		revisionNo: int( data.revision_no ),
		triggerId: str( data.trigger_id ),
		createdAt: nstr( data.created_at ),
	};
}

function issues( raw: unknown ): ErrorDetail[] {
	return list( raw ).flatMap( ( entry ): ErrorDetail[] => {
		const item = obj( entry );
		return typeof item.code === 'string'
			? [ { code: item.code, pointer: str( item.pointer ) } ]
			: [];
	} );
}

export function parseFlowSummary( raw: unknown ): FlowSummary {
	const data = obj( raw );
	const deliveries = obj( data.deliveries );
	const counts: Record< string, number > = {};
	for ( const [ state, count ] of Object.entries(
		obj( deliveries.counts )
	) ) {
		counts[ state ] = int( count );
	}

	return {
		id: int( data.id ),
		name: str( data.name ),
		enabled: data.enabled === true,
		hasDraft: data.has_draft === true,
		lockVersion: int( data.lock_version ),
		updatedAt: nstr( data.updated_at ),
		activeRevision: revision( data.active_revision ),
		destinationHost: nstr( data.destination_host ),
		deliveries:
			data.deliveries === null || data.deliveries === undefined
				? null
				: {
						days: int( deliveries.recent_days, 7 ),
						counts,
						lastAt: nstr( deliveries.last_at ),
						last: lastDelivery( deliveries.last ),
					},
	};
}

export function parseFlowDetail( raw: unknown ): FlowDetail {
	const data = obj( raw );
	const source = data.definition_source;

	return {
		...parseFlowSummary( raw ),
		definition: nstr( data.definition ),
		definitionSource:
			source === 'draft' || source === 'active' ? source : 'none',
		issues: issues( data.issues ),
		draftPublished: data.draft_published === true,
	};
}

export interface FlowQuery {
	page: number;
	perPage: number;
	search?: string;
	enabled?: boolean;
	view?: FlowView;
	trigger?: string;
	orderby?: 'updated' | 'name';
}

export async function listFlows(
	client: Client,
	query: FlowQuery
): Promise< FlowPage > {
	const { data } = await client.get( 'flows', {
		page: query.page,
		per_page: query.perPage,
		search: query.search === '' ? undefined : query.search,
		enabled: query.enabled,
		view: query.view,
		trigger: query.trigger,
		orderby: query.orderby,
	} );
	const page = obj( data );

	return {
		items: list( page.items ).map( parseFlowSummary ),
		total: int( page.total ),
		totalPages: int( page.total_pages, 1 ),
		views: viewCounts( page.views ),
	};
}

export async function getFlow(
	client: Client,
	id: number
): Promise< FlowDetail > {
	return parseFlowDetail( ( await client.get( `flows/${ id }` ) ).data );
}

/**
 * Copies a flow as a new, disabled flow that is not published (its draft is the original's
 * draft or published revision).
 *
 * @param client Client.
 * @param id     Flow to copy.
 */
export async function duplicateFlow(
	client: Client,
	id: number
): Promise< FlowSummary > {
	return parseFlowSummary(
		( await client.send( 'POST', `flows/${ id }/duplicate` ) ).data
	);
}

/**
 * Creates a disabled flow. With a definition, the flow starts with it as its draft, in one
 * request, and the answer holds the draft's issues.
 *
 * @param client     Client.
 * @param name       Name.
 * @param definition Definition text, from the add-flow wizard.
 */
export async function createFlow(
	client: Client,
	name: string,
	definition?: string
): Promise< FlowSummary & { issues: ErrorDetail[] } > {
	const { data } = await client.send(
		'POST',
		'flows',
		definition === undefined ? { name } : { name, definition }
	);

	return {
		...parseFlowSummary( data ),
		issues: issues( obj( data ).issues ),
	};
}

/**
 * Saves the draft and/or renames. The answer is the summary and, for a draft, its issues.
 *
 * @param client            Client.
 * @param id                Flow.
 * @param lock              Lock version read.
 * @param change            Name and/or definition text.
 * @param change.name
 * @param change.definition
 */
export async function saveFlow(
	client: Client,
	id: number,
	lock: number,
	change: { name?: string; definition?: string }
): Promise< FlowSummary & { issues: ErrorDetail[] } > {
	const { data } = await client.send( 'PATCH', `flows/${ id }`, {
		lock_version: lock,
		...change,
	} );

	return {
		...parseFlowSummary( data ),
		issues: issues( obj( data ).issues ),
	};
}

export async function flowAction(
	client: Client,
	id: number,
	lock: number,
	action: 'publish' | 'enable' | 'disable' | 'discard'
): Promise< FlowSummary > {
	return parseFlowSummary(
		(
			await client.send( 'POST', `flows/${ id }/${ action }`, {
				lock_version: lock,
			} )
		).data
	);
}

export interface RevisionInfo extends RevisionSummary {
	/** Whether this is the revision the flow sends with. */
	active: boolean;
}

export interface RevisionPage {
	items: RevisionInfo[];
	total: number;
}

function revisionInfo( raw: unknown ): RevisionInfo {
	const data = obj( raw );
	return {
		id: int( data.id ),
		revisionNo: int( data.revision_no ),
		triggerId: str( data.trigger_id ),
		createdAt: nstr( data.created_at ),
		active: data.active === true,
	};
}

/**
 * One page of a flow's published revisions, newest first.
 *
 * @param client  Client.
 * @param id      Flow.
 * @param page    Page, from 1.
 * @param perPage Revisions per page.
 */
export async function listRevisions(
	client: Client,
	id: number,
	page = 1,
	perPage = 20
): Promise< RevisionPage > {
	const data = obj(
		(
			await client.get( `flows/${ id }/revisions`, {
				page,
				per_page: perPage,
			} )
		).data
	);

	return {
		items: list( data.items ).map( revisionInfo ),
		total: int( data.total ),
	};
}

/**
 * One published revision of a flow, with its definition text; read-only.
 *
 * @param client     Client.
 * @param id         Flow.
 * @param revisionId Revision ID.
 */
export async function getRevision(
	client: Client,
	id: number,
	revisionId: number
): Promise< RevisionInfo & { definition: string | null } > {
	const { data } = await client.get(
		`flows/${ id }/revisions/${ revisionId }`
	);

	return {
		...revisionInfo( data ),
		definition: nstr( obj( data ).definition ),
	};
}

export async function deleteFlow(
	client: Client,
	id: number,
	lock: number
): Promise< void > {
	await client.send( 'DELETE', `flows/${ id }`, { lock_version: lock } );
}

export interface OptionsSchema {
	[ key: string ]: unknown;
}

export interface TriggerInfo {
	id: string;
	label: string;
	description: string;
	source: string;
	optionsSchema: OptionsSchema;
	/** IDs of the providers whose fields the trigger offers. */
	providers: string[];
}

export interface FieldInfo {
	id: string;
	label: string;
	/** A value type name, such as `string` or `array`. */
	type: string;
	nullable: boolean;
	sensitivity: string;
	description: string;
	/** For a list: the type of its items, when declared. */
	itemType: string | null;
	/** For a list of objects: the fields of each item, when declared. */
	itemSchema: FieldInfo[] | null;
}

export interface ProviderInfo {
	id: string;
	label: string;
	fields: FieldInfo[];
}

export interface TransformerInfo {
	id: string;
	label: string;
	description: string;
	category: string;
	acceptedTypes: string[];
	outputTypes: string[];
	optionsSchema: OptionsSchema;
	/** The first synthetic example, such as `"849.00" → 84900`; null when there is none. */
	example: string | null;
}

export interface OperatorInfo {
	id: string;
	label: string;
	leftTypes: string[];
	/** `none` (no right side), `same_type`, `element_of` or `independent`. */
	relation: string;
	rightTypes: string[];
}

export interface Catalog {
	schemaVersion: number;
	triggers: TriggerInfo[];
	methods: string[];
	authenticationTypes: string[];
	limits: Record< string, number >;
	/** Synthetic sample labels by trigger ID, then sample ID. */
	samples: Record< string, Record< string, string > >;
	providers: ProviderInfo[];
	transformers: TransformerInfo[];
	operators: OperatorInfo[];
	/** The catalog as sent. */
	raw: Data;
}

/**
 * A transformer example as `input → output`, each written as compact JSON; null when it has
 * no input or output.
 *
 * @param raw Example from the catalog.
 */
function example( raw: unknown ): string | null {
	const item = obj( raw );
	if ( ! ( 'input' in item ) || ! ( 'output' in item ) ) {
		return null;
	}
	const text = ( value: unknown ) => {
		const written = JSON.stringify( value );
		return written.length > 40 ? `${ written.slice( 0, 39 ) }…` : written;
	};

	return `${ text( item.input ) } → ${ text( item.output ) }`;
}

function strings( value: unknown ): string[] {
	return list( value ).filter(
		( entry ): entry is string => typeof entry === 'string'
	);
}

function fieldInfo( raw: unknown ): FieldInfo {
	const item = obj( raw );
	return {
		id: str( item.id ),
		label: str( item.label, str( item.id ) ),
		type: str( item.type ),
		nullable: item.nullable === true,
		sensitivity: str( item.sensitivity, 'standard' ),
		description: str( item.description ),
		itemType: nstr( item.item_type ),
		itemSchema: Array.isArray( item.item_schema )
			? item.item_schema.map( fieldInfo )
			: null,
	};
}

export async function getCatalog( client: Client ): Promise< Catalog > {
	const data = obj( ( await client.get( 'catalog' ) ).data );
	const limits: Record< string, number > = {};
	for ( const [ key, value ] of Object.entries( obj( data.limits ) ) ) {
		limits[ key ] = int( value );
	}

	const samples: Record< string, Record< string, string > > = {};
	for ( const [ trigger, entries ] of Object.entries(
		obj( data.samples )
	) ) {
		samples[ trigger ] = {};
		for ( const [ id, label ] of Object.entries( obj( entries ) ) ) {
			( samples[ trigger ] as Record< string, string > )[ id ] = str(
				label,
				id
			);
		}
	}

	return {
		schemaVersion: int( data.schema_version, 1 ),
		triggers: list( data.triggers ).map( ( entry ) => {
			const item = obj( entry );
			return {
				id: str( item.id ),
				label: str( item.label, str( item.id ) ),
				description: str( item.description ),
				source: str( item.source ),
				optionsSchema: obj( item.options_schema ),
				providers: strings( item.providers ),
			};
		} ),
		methods: strings( data.methods ),
		authenticationTypes: strings( data.authentication_types ),
		limits,
		samples,
		providers: list( data.providers ).map( ( entry ) => {
			const item = obj( entry );
			return {
				id: str( item.id ),
				label: str( item.label, str( item.id ) ),
				fields: list( item.fields ).map( fieldInfo ),
			};
		} ),
		transformers: list( data.transformers ).map( ( entry ) => {
			const item = obj( entry );
			return {
				id: str( item.id ),
				label: str( item.label, str( item.id ) ),
				description: str( item.description ),
				category: str( item.category ),
				acceptedTypes: strings( item.accepted_types ),
				outputTypes: strings( item.output_types ),
				optionsSchema: obj( item.options_schema ),
				example: example( list( item.examples )[ 0 ] ),
			};
		} ),
		operators: list( data.operators ).map( ( entry ) => {
			const item = obj( entry );
			return {
				id: str( item.id ),
				label: str( item.label, str( item.id ) ),
				leftTypes: strings( item.left_types ),
				relation: str( item.relation, 'independent' ),
				rightTypes: strings( item.right_types ),
			};
		} ),
		raw: data,
	};
}

export interface Sample {
	kind: 'synthetic' | 'record';
	id: string | number;
	type?: string;
	label: string;
}

/**
 * How a request names a sample: a synthetic sample's ID, or a record's type and ID.
 *
 * @param sample Sample.
 */
export function sampleReference( sample: Sample ): Record< string, unknown > {
	return sample.kind === 'synthetic'
		? { synthetic: sample.id }
		: { type: sample.type ?? 'post', id: sample.id };
}

export async function listSamples(
	client: Client,
	trigger: string
): Promise< Sample[] > {
	const { data } = await client.get( 'samples', { trigger } );
	return list( obj( data ).items ).flatMap( ( entry ): Sample[] => {
		const item = obj( entry );
		if ( item.kind === 'synthetic' && typeof item.id === 'string' ) {
			return [
				{
					kind: 'synthetic',
					id: item.id,
					label: str( item.label, item.id ),
				},
			];
		}

		if ( item.kind === 'record' && typeof item.id === 'number' ) {
			return [
				{
					kind: 'record',
					id: item.id,
					type: str( item.type, 'post' ),
					label: str( item.label, `#${ item.id }` ),
				},
			];
		}

		return [];
	} );
}

export interface PreviewRequest {
	method: string;
	urlMasked: string;
	headerNames: string[];
	contentType: string | null;
	body: string | null;
	authentication: string;
	timeout: number;
}

/**
 * One evaluation step: where in the definition, what happened, and safe attributes (codes,
 * types, counts, outcomes, and a short preview of a standard-sensitivity final value). An
 * intermediate transformer result is described by its type and sensitivity only (ADR-0014).
 */
export interface TraceEntry {
	pointer: string;
	step: string;
	attributes: Record< string, string | number | boolean >;
}

export interface PreviewResult {
	valid: boolean;
	matched: boolean;
	payloadJson: string | null;
	request: PreviewRequest | null;
	redacted: boolean;
	trace: TraceEntry[];
	traceTruncated: boolean;
	warnings: ErrorDetail[];
	errors: ErrorDetail[];
}

function traceEntries( raw: unknown ): TraceEntry[] {
	return list( raw ).flatMap( ( entry ): TraceEntry[] => {
		const item = obj( entry );
		if (
			typeof item.pointer !== 'string' ||
			typeof item.step !== 'string'
		) {
			return [];
		}

		const attributes: Record< string, string | number | boolean > = {};
		for ( const [ key, value ] of Object.entries(
			obj( item.attributes )
		) ) {
			if (
				typeof value === 'string' ||
				typeof value === 'boolean' ||
				( typeof value === 'number' && Number.isSafeInteger( value ) )
			) {
				attributes[ key ] = value;
			}
		}

		return [ { pointer: item.pointer, step: item.step, attributes } ];
	} );
}

export function parsePreview( raw: unknown ): PreviewResult {
	const data = obj( raw );
	const request =
		data.request === null || data.request === undefined
			? null
			: obj( data.request );

	return {
		valid: data.valid === true,
		matched: data.matched === true,
		payloadJson: nstr( data.payload_json ),
		request:
			request === null
				? null
				: {
						method: str( request.method ),
						urlMasked: str( request.url_masked ),
						headerNames: list( request.header_names ).filter(
							( name ): name is string => typeof name === 'string'
						),
						contentType: nstr( request.content_type ),
						body: nstr( request.body ),
						authentication: str( request.authentication, 'none' ),
						timeout: int( request.timeout ),
					},
		redacted: data.redacted === true,
		trace: traceEntries( data.trace ),
		traceTruncated: data.trace_truncated === true,
		warnings: issues( data.warnings ),
		errors: issues( data.errors ),
	};
}

/**
 * Previews a stored flow at the lock version read, or an unsaved definition. Never sends.
 *
 * @param client Client.
 * @param target A stored flow, or definition text.
 * @param sample The sample to run against.
 */
export async function preview(
	client: Client,
	target: { flowId: number; lock: number } | { definition: string },
	sample: Sample
): Promise< PreviewResult > {
	const reference = sampleReference( sample );
	const body: Record< string, unknown > =
		'definition' in target
			? { definition: target.definition, sample: reference }
			: {
					flow_id: target.flowId,
					lock_version: target.lock,
					sample: reference,
				};

	return parsePreview(
		( await client.send( 'POST', 'preview', body ) ).data
	);
}

export interface CredentialOption {
	uuid: string;
	name: string;
	type: string;
}

/**
 * Active credentials, for choosing one in the destination tab. Needs the credentials
 * capability; secrets are never part of the answer.
 *
 * @param client Client.
 */
export async function listCredentials(
	client: Client
): Promise< CredentialOption[] > {
	const { data } = await client.get( 'credentials', {
		status: 'active',
		per_page: 100,
	} );
	return list( obj( data ).items ).flatMap( ( entry ): CredentialOption[] => {
		const item = obj( entry );
		return typeof item.uuid === 'string'
			? [
					{
						uuid: item.uuid,
						name: str( item.name, item.uuid ),
						type: str( item.type ),
					},
				]
			: [];
	} );
}
