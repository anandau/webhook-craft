/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import type { ComponentProps, MouseEvent } from 'react';

type Props = ComponentProps< typeof Button > & { disabled?: boolean };

/**
 * A button that stays in the tab order and is announced as unavailable while it is disabled,
 * so its label still explains what it would do.
 *
 * The components of WordPress 6.6, the floor (D34), do not know Button's
 * `accessibleWhenDisabled` and pass it to the DOM, where React warns about it. This sets
 * `aria-disabled` itself and ignores clicks while disabled, which works the same on every
 * supported version without a private or experimental prop.
 *
 * @param props          Button props.
 * @param props.disabled Whether the button does nothing.
 * @param props.onClick  Called on a click while enabled.
 */
export function FocusableButton( {
	disabled = false,
	onClick,
	...props
}: Props ) {
	const click = (
		event: MouseEvent< HTMLButtonElement & HTMLAnchorElement >
	) => {
		if ( disabled ) {
			event.preventDefault();
			return;
		}
		onClick?.( event );
	};

	return (
		<Button
			{ ...( props as ComponentProps< typeof Button > ) }
			aria-disabled={ disabled ? true : undefined }
			onClick={ click }
		/>
	);
}
