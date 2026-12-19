/**
 * WordPress dependencies
 */
import { TextareaControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { useDraft } from '../editor/drafts';
import { JsonError, parseJson, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { jsonMessage } from '../messages';

interface Props {
	/** Draft key, such as `payload` or `destination/query`. */
	draftKey: string;
	label: string;
	help?: string;
	value: JsonValue;
	/** Called with each accepted value, null included. */
	onChange: ( value: JsonValue ) => void;
	/** Further check of a parsed value: why it is not accepted, or null. */
	accept?: ( value: JsonValue ) => string | null;
	rows?: number;
}

/**
 * JSON text for one part of a definition, parsed exactly as it is typed. Text that is not
 * accepted stays on screen with the reason, keeps the last accepted value in the definition,
 * and blocks saving and publishing.
 *
 * @param props          Props.
 * @param props.draftKey
 * @param props.label
 * @param props.help
 * @param props.value
 * @param props.onChange
 * @param props.accept
 * @param props.rows
 */
export function JsonTextField( {
	draftKey,
	label,
	help,
	value,
	onChange,
	accept,
	rows = 16,
}: Props ) {
	const draft = useDraft(
		draftKey,
		stringifyJson( value ),
		stringifyJson( value, 2 )
	);

	return (
		<div className="webhook-craft-json-field">
			<TextareaControl
				__nextHasNoMarginBottom
				label={ label }
				help={ draft.error ?? help }
				value={ draft.text }
				rows={ rows }
				spellCheck={ false }
				className={ draft.error === null ? undefined : 'is-invalid' }
				onChange={ ( next: string ) => {
					let parsed: JsonValue;
					try {
						parsed = parseJson( next );
					} catch ( failure ) {
						draft.set( {
							text: next,
							error:
								failure instanceof JsonError
									? jsonMessage( failure )
									: String( failure ),
							accepted: null,
						} );
						return;
					}

					const refused =
						accept === undefined ? null : accept( parsed );
					draft.set( {
						text: next,
						error: refused,
						accepted:
							refused === null ? stringifyJson( parsed ) : null,
					} );
					if ( refused === null ) {
						onChange( parsed );
					}
				} }
			/>
		</div>
	);
}
