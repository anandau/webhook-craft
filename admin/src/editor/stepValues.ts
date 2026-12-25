/**
 * The value after each formatting step, shown while a payload field is edited in its drawer.
 *
 * The drawer previews just that field on the trigger's made-up sample data. For such data only,
 * the server's trace holds each step's result, personal values included (ADR-0014 §5
 * amendment); a real record never shows them. A preview never sends.
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { PreviewResult, TraceEntry } from '../api/flows';
import type { JsonObject } from '../json/strict';
import { pointerOf } from './trace';

/**
 * Previews a payload built from one node, on the trigger's sample data; null when the trigger
 * has no sample.
 */
export type SamplePreview =
	( ( payload: JsonObject ) => Promise< PreviewResult > ) | null;

export const SamplePreviewContext = createContext< SamplePreview >( null );

export function useSamplePreview(): SamplePreview {
	return useContext( SamplePreviewContext );
}

/** What the drawer's sample preview recorded, by builder path. */
export interface StepValues {
	/** Trace entries recorded at a builder path inside the edited field. */
	at: ( path: string ) => TraceEntry[];
}

export const StepValuesContext = createContext< StepValues | null >( null );

export function useStepValues(): StepValues | null {
	return useContext( StepValuesContext );
}

/**
 * Reads a preview of a one-field payload as if it were recorded at the field's place: the
 * field was previewed as the payload's only entry, `/payload/entries/0/value`.
 *
 * @param result Preview of the one-field payload.
 * @param path   Builder path of the field's value, such as `payload/tree/entries/3/value`.
 */
export function stepValues( result: PreviewResult, path: string ): StepValues {
	const base = pointerOf( path );
	const previewed = '/payload/entries/0/value';
	const byPointer = new Map< string, TraceEntry[] >();
	for ( const entry of result.trace ) {
		if (
			entry.pointer !== previewed &&
			! entry.pointer.startsWith( previewed + '/' )
		) {
			continue;
		}
		const pointer = base + entry.pointer.slice( previewed.length );
		byPointer.set( pointer, [
			...( byPointer.get( pointer ) ?? [] ),
			entry,
		] );
	}

	return { at: ( at ) => byPointer.get( pointerOf( at ) ) ?? [] };
}
