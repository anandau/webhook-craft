/**
 * WordPress dependencies
 */
import { Component } from '@wordpress/element';
import type { ReactNode } from 'react';

interface Props {
	/** Shown instead of the children once they fail to render. */
	fallback: ReactNode;
	children: ReactNode;
}

interface State {
	failed: boolean;
}

/**
 * Renders the fallback when the children throw while rendering, so one failing part (for
 * example, DataViews on an unexpected setup) never blanks the whole screen (ADR-0022 §5).
 */
export class ErrorBoundary extends Component< Props, State > {
	override state: State = { failed: false };

	static getDerivedStateFromError(): State {
		return { failed: true };
	}

	override render(): ReactNode {
		return this.state.failed ? this.props.fallback : this.props.children;
	}
}
