/**
 * WordPress dependencies
 */
import { TextareaControl } from '@wordpress/components';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { JsonError, parseJson, stringifyJson } from '../json/strict';
import type { JsonValue } from '../json/strict';
import { jsonMessage } from '../messages';

interface Props {
	label: string;
	help?: string;
	value: JsonValue;
	/** Called with each accepted value, or with null while the text is not accepted. */
	onChange: ( value: JsonValue | null ) => void;
	rows?: number;
}

/**
 * JSON text for one part of a definition, parsed exactly as it is typed. Text that is not
 * accepted keeps the last accepted value out of the definition and says why.
 *
 * @param props          Props.
 * @param props.label
 * @param props.help
 * @param props.value
 * @param props.onChange
 * @param props.rows
 */
export function JsonTextField( {
	label,
	help,
	value,
	onChange,
	rows = 16,
}: Props ) {
	const [ draft, setDraft ] = useState( () => stringifyJson( value, 2 ) );
	const [ error, setError ] = useState< string | null >( null );

	return (
		<div className="webhook-craft-json-field">
			<TextareaControl
				__nextHasNoMarginBottom
				label={ label }
				help={ error ?? help }
				value={ draft }
				rows={ rows }
				spellCheck={ false }
				className={ error === null ? undefined : 'is-invalid' }
				onChange={ ( next: string ) => {
					setDraft( next );
					try {
						const parsed = parseJson( next );
						setError( null );
						onChange( parsed );
					} catch ( failure ) {
						setError(
							failure instanceof JsonError
								? jsonMessage( failure )
								: String( failure )
						);
						onChange( null );
					}
				} }
			/>
		</div>
	);
}
