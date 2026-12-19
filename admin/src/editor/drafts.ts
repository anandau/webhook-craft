/**
 * The text typed into the editor's text fields, kept by the editor and not by each field,
 * so it survives switching tabs and can block saving and publishing while any of it is not
 * accepted.
 *
 * A draft is keyed by `tab/member…` (for example `destination/query`). It remembers the
 * value it last produced: when the definition holds another value there (a reload or
 * another control changed it), the field shows the definition's value instead.
 */

/**
 * WordPress dependencies
 */
import { createContext, useContext, useState } from '@wordpress/element';

export interface Draft {
	text: string;
	/** Why the text is not accepted, or null when it is. */
	error: string | null;
	/** Compact form of the value the text produced; null while it is not accepted. */
	accepted: string | null;
}

export interface Drafts {
	get: ( key: string ) => Draft | undefined;
	set: ( key: string, draft: Draft ) => void;
	/** Forgets the drafts under a key, such as a trigger's options when the trigger changes. */
	clear: ( prefix: string ) => void;
}

export const DraftsContext = createContext< Drafts | null >( null );

export function useDrafts(): Drafts | null {
	return useContext( DraftsContext );
}

/**
 * Keys of the drafts that are not accepted.
 *
 * @param drafts Drafts by key.
 */
export function invalidKeys( drafts: ReadonlyMap< string, Draft > ): string[] {
	return Array.from( drafts.entries() )
		.filter( ( [ , draft ] ) => draft.error !== null )
		.map( ( [ key ] ) => key );
}

export function withDraft(
	drafts: ReadonlyMap< string, Draft >,
	key: string,
	draft: Draft
): ReadonlyMap< string, Draft > {
	const next = new Map( drafts );
	next.set( key, draft );
	return next;
}

export function withoutDrafts(
	drafts: ReadonlyMap< string, Draft >,
	prefix: string
): ReadonlyMap< string, Draft > {
	const next = new Map(
		Array.from( drafts.entries() ).filter(
			( [ key ] ) => key !== prefix && ! key.startsWith( prefix + '/' )
		)
	);
	return next.size === drafts.size ? drafts : next;
}

/**
 * The text a field shows and a setter for it. Outside an editor the field keeps its own text.
 *
 * @param key     Draft key.
 * @param current Compact form of the value the definition holds now.
 * @param shown   Text for that value when there is no draft.
 */
export function useDraft(
	key: string,
	current: string,
	shown: string
): {
	text: string;
	error: string | null;
	set: ( draft: Draft ) => void;
} {
	const drafts = useDrafts();
	const [ local, setLocal ] = useState< Draft | undefined >( undefined );
	const draft = drafts === null ? local : drafts.get( key );
	const live =
		draft !== undefined &&
		( draft.error !== null || draft.accepted === current );

	return {
		text: live ? draft.text : shown,
		error: live ? draft.error : null,
		set: ( next ) =>
			drafts === null ? setLocal( next ) : drafts.set( key, next ),
	};
}
