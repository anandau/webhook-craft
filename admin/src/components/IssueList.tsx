/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ErrorDetail } from '../api/client';
import { codeMessage } from '../messages';

const PARTS: Record< string, string > = {
	trigger: __( 'Trigger', 'webhook-craft' ),
	conditions: __( 'Conditions', 'webhook-craft' ),
	payload: __( 'Payload', 'webhook-craft' ),
	destination: __( 'Destination', 'webhook-craft' ),
	delivery: __( 'Delivery', 'webhook-craft' ),
};

const FIELDS: Record< string, string > = {
	'/destination/url': __( 'Send to (HTTPS address)', 'webhook-craft' ),
	'/destination/method': __( 'Method', 'webhook-craft' ),
	'/destination/body_format': __( 'Body format', 'webhook-craft' ),
	'/destination/timeout_seconds': __( 'Timeout', 'webhook-craft' ),
	'/destination/authentication': __( 'Authentication', 'webhook-craft' ),
	'/destination/authentication/type': __(
		'Authentication type',
		'webhook-craft'
	),
	'/destination/authentication/credential': __(
		'Credential',
		'webhook-craft'
	),
	'/delivery/max_attempts': __( 'Attempts', 'webhook-craft' ),
	'/delivery/retry_mode': __( 'Retry mode', 'webhook-craft' ),
	'/delivery/missing_value_policy': __(
		'When a value is missing',
		'webhook-craft'
	),
	'/trigger/id': __( 'When this happens', 'webhook-craft' ),
};

/**
 * Where in the flow a JSON Pointer points, in words: the tab, then the field or entry.
 *
 * @param pointer JSON Pointer into the definition.
 */
export function issueLocation( pointer: string ): string {
	if ( pointer === '' ) {
		return '';
	}
	const field = FIELDS[ pointer ];
	const parts = pointer.split( '/' ).slice( 1 );
	const tab = PARTS[ parts[ 0 ] ?? '' ] ?? '';
	if ( field !== undefined ) {
		return `${ tab } → ${ field }`;
	}
	const list = parts[ 1 ];
	const index = Number.parseInt( parts[ 2 ] ?? '', 10 );
	if ( parts[ 0 ] === 'destination' && ! Number.isNaN( index ) ) {
		return sprintf(
			/* translators: 1: tab name, 2: "Header" or "Query parameter", 3: row number. */
			__( '%1$s → %2$s %3$d', 'webhook-craft' ),
			tab,
			list === 'headers'
				? __( 'Header', 'webhook-craft' )
				: __( 'Query parameter', 'webhook-craft' ),
			index + 1
		);
	}
	if (
		parts[ 0 ] === 'payload' &&
		list === 'entries' &&
		! Number.isNaN( index )
	) {
		return sprintf(
			/* translators: 1: tab name, 2: entry number. */
			__( '%1$s → entry %2$d', 'webhook-craft' ),
			tab,
			index + 1
		);
	}

	return tab;
}

/**
 * Validation issues: a sentence for each, where it is, and the stable code in small type for
 * support. The server is authoritative: these are its findings.
 *
 * @param props        Props.
 * @param props.issues Issues.
 * @param props.status Notice style.
 */
export function IssueList( {
	issues,
	status = 'warning',
}: {
	issues: readonly ErrorDetail[];
	status?: 'warning' | 'error';
} ) {
	if ( issues.length === 0 ) {
		return null;
	}

	return (
		<Notice status={ status } isDismissible={ false }>
			<ul className="webhook-craft-issues">
				{ issues.map( ( issue, index ) => {
					const where = issueLocation( issue.pointer );
					return (
						<li
							key={ `${ issue.pointer }-${ issue.code }-${ index }` }
						>
							{ where !== '' && (
								<strong className="webhook-craft-issue-where">
									{ where }:{ ' ' }
								</strong>
							) }
							{ codeMessage( issue.code ) ??
								__(
									'This setting is not valid.',
									'webhook-craft'
								) }{ ' ' }
							<code className="webhook-craft-issue-code">
								{ issue.code }
							</code>
						</li>
					);
				} ) }
			</ul>
		</Notice>
	);
}
