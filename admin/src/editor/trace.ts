/**
 * The preview's evaluation trace, in words, and by place in the definition, so the builders
 * can show each row's last preview result and mark the step that failed.
 *
 * The server decides what a trace may hold (ADR-0014, decision D8): a final value appears only
 * as a short preview of a standard-sensitivity scalar, and an intermediate transformer result
 * only by its type and sensitivity. For made-up sample data only, it also previews each step's
 * result and personal values (ADR-0014 §5 amendment). Nothing here adds a value.
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ErrorDetail } from '../api/client';
import type { PreviewResult, TraceEntry } from '../api/flows';

/**
 * The definition pointer of a builder path: `payload/tree/entries/0/value` is
 * `/payload/entries/0/value`.
 *
 * @param path Builder path (a drafts key).
 */
export function pointerOf( path: string ): string {
	const parts = path.split( '/' );
	if ( parts.length < 2 || parts[ 1 ] !== 'tree' ) {
		return '/' + path;
	}

	return [ '', parts[ 0 ], ...parts.slice( 2 ) ].join( '/' );
}

function typeWord( type: unknown ): string {
	switch ( type ) {
		case 'string':
			return __( 'text', 'webhook-craft' );
		case 'integer':
			return __( 'whole number', 'webhook-craft' );
		case 'decimal':
			return __( 'decimal', 'webhook-craft' );
		case 'boolean':
			return __( 'true/false', 'webhook-craft' );
		case 'datetime':
			return __( 'date and time', 'webhook-craft' );
		case 'null':
			return __( 'null', 'webhook-craft' );
		case 'object':
			return __( 'object', 'webhook-craft' );
		case 'array':
			return __( 'list', 'webhook-craft' );
		case 'json_number':
			return __( 'JSON number', 'webhook-craft' );
		case 'missing':
			return __( 'missing', 'webhook-craft' );
		case 'omitted':
			return __( 'left out', 'webhook-craft' );
		default:
			return typeof type === 'string'
				? type
				: __( 'unknown', 'webhook-craft' );
	}
}

function outcome( value: unknown ): string {
	return value === true
		? __( 'yes', 'webhook-craft' )
		: __( 'no', 'webhook-craft' );
}

/**
 * A final value as the trace describes it: its type, and its short preview, item count, or a
 * note that it is hidden.
 *
 * @param attributes Entry attributes.
 */
export function valueLabel( attributes: TraceEntry[ 'attributes' ] ): string {
	const type = typeWord( attributes.type );
	if ( typeof attributes.count === 'number' ) {
		return sprintf(
			/* translators: 1: type, 2: number of items. */
			_n(
				'%1$s with %2$d item',
				'%1$s with %2$d items',
				attributes.count,
				'webhook-craft'
			),
			type,
			attributes.count
		);
	}

	if ( attributes.redacted === true ) {
		return sprintf(
			/* translators: %s: type. */
			__( '%s (value hidden: personal or secret data)', 'webhook-craft' ),
			type
		);
	}

	if ( typeof attributes.preview === 'string' ) {
		const shown =
			attributes.type === 'string'
				? JSON.stringify( attributes.preview )
				: attributes.preview;
		return sprintf(
			/* translators: 1: type, 2: value preview. */
			__( '%1$s %2$s', 'webhook-craft' ),
			type,
			shown
		);
	}

	return type;
}

/**
 * One step in words.
 *
 * @param entry Trace entry.
 */
export function stepLabel( entry: TraceEntry ): string {
	const text = stepText( entry );
	const index = entry.attributes.index;

	return typeof index === 'number'
		? sprintf(
				/* translators: 1: item number, counted from 1, 2: what happened. */
				__( 'Item %1$d: %2$s', 'webhook-craft' ),
				index + 1,
				text
			)
		: text;
}

function stepText( entry: TraceEntry ): string {
	const a = entry.attributes;

	switch ( entry.step ) {
		case 'conditions.evaluated':
			return a.matched === true
				? __( 'Conditions passed', 'webhook-craft' )
				: __( 'Conditions did not pass', 'webhook-craft' );
		case 'condition.group':
			return sprintf(
				/* translators: 1: "all" or "any", 2: yes or no. */
				__( 'Group (%1$s): %2$s', 'webhook-craft' ),
				a.mode === 'any'
					? __( 'any', 'webhook-craft' )
					: __( 'all', 'webhook-craft' ),
				outcome( a.result )
			);
		case 'condition.rule':
			if ( a.missing === 'left' || a.missing === 'right' ) {
				return sprintf(
					/* translators: 1: comparison ID, 2: yes or no, 3: "left" or "right". */
					__(
						'Rule %1$s: %2$s (the %3$s side was missing)',
						'webhook-craft'
					),
					String( a.operator ?? '' ),
					outcome( a.result ),
					a.missing === 'left'
						? __( 'left', 'webhook-craft' )
						: __( 'right', 'webhook-craft' )
				);
			}

			return sprintf(
				/* translators: 1: comparison ID, 2: yes or no. */
				__( 'Rule %1$s: %2$s', 'webhook-craft' ),
				String( a.operator ?? '' ),
				outcome( a.result )
			);
		case 'condition.skipped':
			return __(
				'Not checked: the group was already decided',
				'webhook-craft'
			);
		case 'field.resolved':
			return a.missing === true
				? __( 'Field missing in the sample', 'webhook-craft' )
				: __( 'Field read', 'webhook-craft' );
		case 'transform.applied':
			return sprintf(
				/* translators: 1: transformer ID, 2: result type. */
				__( '%1$s gave %2$s', 'webhook-craft' ),
				String( a.id ?? '' ),
				typeWord( a.type )
			);
		case 'transform.skipped':
			return sprintf(
				/* translators: %s: transformer ID. */
				__( '%s skipped: the value was missing', 'webhook-craft' ),
				String( a.id ?? '' )
			);
		case 'missing.policy':
			return sprintf(
				/* translators: %s: missing-value policy. */
				__( 'Value missing; policy "%s" applied', 'webhook-craft' ),
				String( a.policy ?? '' )
			);
		case 'node.evaluated':
			return sprintf(
				/* translators: %s: value description. */
				__( 'Result: %s', 'webhook-craft' ),
				valueLabel( a )
			);
		case 'collection.iterated':
			return sprintf(
				/* translators: 1: number of source items, 2: number of output items. */
				__( '%1$d items in, %2$d out', 'webhook-craft' ),
				typeof a.count === 'number' ? a.count : 0,
				typeof a.output === 'number' ? a.output : 0
			);
		default:
			return entry.step;
	}
}

/**
 * What the last preview found at each place, for the builder rows.
 */
export interface PreviewMarks {
	/** Steps recorded exactly at a pointer. */
	at: ( pointer: string ) => TraceEntry[];
	/** Errors at a pointer or inside it. */
	errorsIn: ( pointer: string ) => ErrorDetail[];
}

export function previewMarks( result: PreviewResult ): PreviewMarks {
	const byPointer = new Map< string, TraceEntry[] >();
	for ( const entry of result.trace ) {
		byPointer.set( entry.pointer, [
			...( byPointer.get( entry.pointer ) ?? [] ),
			entry,
		] );
	}

	return {
		at: ( pointer ) => byPointer.get( pointer ) ?? [],
		errorsIn: ( pointer ) =>
			result.errors.filter(
				( error ) =>
					error.pointer === pointer ||
					error.pointer.startsWith( pointer + '/' )
			),
	};
}

/**
 * The last preview's marks while it still describes what is on screen; null otherwise.
 */
export const PreviewMarksContext = createContext< PreviewMarks | null >( null );

export function usePreviewMarks(): PreviewMarks | null {
	return useContext( PreviewMarksContext );
}
