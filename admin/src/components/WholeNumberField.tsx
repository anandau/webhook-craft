/**
 * WordPress dependencies
 */
import { TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useDraft } from '../editor/drafts';

interface Props {
	draftKey: string;
	label: string;
	help?: string | undefined;
	value: number | null;
	min?: number | undefined;
	max?: number | undefined;
	/** Whether the field may be left empty, which removes the value. */
	optional?: boolean;
	onChange: ( value: number | null ) => void;
}

/**
 * A whole number typed as text. Text that is not a whole number stays on screen with the
 * reason and blocks saving and publishing.
 *
 * @param props          Props.
 * @param props.draftKey
 * @param props.label
 * @param props.help
 * @param props.value
 * @param props.min
 * @param props.max
 * @param props.optional
 * @param props.onChange
 */
export function WholeNumberField( {
	draftKey,
	label,
	help,
	value,
	min,
	max,
	optional = false,
	onChange,
}: Props ) {
	const current = value === null ? '' : String( value );
	const draft = useDraft( draftKey, current, current );

	return (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			type="number"
			label={ label }
			help={ draft.error ?? help }
			min={ min }
			max={ max }
			value={ draft.text }
			className={ draft.error === null ? '' : 'is-invalid' }
			onChange={ ( next: string ) => {
				const trimmed = next.trim();
				if ( trimmed === '' && optional ) {
					draft.set( { text: next, error: null, accepted: '' } );
					onChange( null );
					return;
				}

				const parsed = Number( trimmed );
				// -0 is not a value a definition can hold (exact JSON rejects it), so it is
				// refused here like any other text that is not a whole number.
				if (
					! /^-?[0-9]+$/.test( trimmed ) ||
					! Number.isSafeInteger( parsed ) ||
					Object.is( parsed, -0 )
				) {
					draft.set( {
						text: next,
						error: __( 'Enter a whole number.', 'webhook-craft' ),
						accepted: null,
					} );
					return;
				}

				draft.set( {
					text: next,
					error: null,
					accepted: String( parsed ),
				} );
				onChange( parsed );
			} }
		/>
	);
}
