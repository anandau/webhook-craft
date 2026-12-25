/**
 * What the formatting drawer needs to offer Ask AI: the flow it belongs to, whether the
 * editor's draft is saved, and a way to save the proposed formatting. The assistant works on the
 * saved draft, so it is offered only while there are no unsaved changes, and applying saves the
 * draft at the proposal's lock version (D102).
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';
import type { JsonObject } from '../json/strict';

export interface FieldAssistant {
	client: Client;
	flowId: number;
	/** The lock version of the draft the editor read or last saved. */
	lockVersion: number;
	/** Whether the editor has changes that are not saved. */
	unsaved: boolean;
	providers: { id: string; name: string }[];
	/**
	 * Saves the draft with one payload field's value replaced, at the given lock version, and
	 * shows the saved draft. Rejects as the save route does, such as on a changed draft.
	 */
	applyField: (
		index: number,
		value: JsonObject,
		lockVersion: number
	) => Promise< void >;
}

export const FieldAssistantContext = createContext< FieldAssistant | null >(
	null
);

export function useFieldAssistant(): FieldAssistant | null {
	return useContext( FieldAssistantContext );
}
