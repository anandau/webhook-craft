/**
 * What the formatting drawer needs to offer Ask AI: the flow it belongs to and whether the
 * editor's draft is saved. The assistant works on the saved draft, so it is offered only while
 * there are no unsaved changes.
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { Client } from '../api/client';

export interface FieldAssistant {
	client: Client;
	flowId: number;
	/** The lock version of the draft the editor read or last saved. */
	lockVersion: number;
	/** Whether the editor has changes that are not saved. */
	unsaved: boolean;
	providers: { id: string; name: string }[];
}

export const FieldAssistantContext = createContext< FieldAssistant | null >(
	null
);

export function useFieldAssistant(): FieldAssistant | null {
	return useContext( FieldAssistantContext );
}
