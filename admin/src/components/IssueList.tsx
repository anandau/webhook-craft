/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ErrorDetail } from '../api/client';
import { codeMessage } from '../messages';

/**
 * Validation issues with their stable codes and the place in the definition they refer to.
 * The server is authoritative: these are its findings, shown as they are, after a message
 * for each code that has one.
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
				{ issues.map( ( issue, index ) => (
					<li key={ `${ issue.pointer }-${ issue.code }-${ index }` }>
						{ codeMessage( issue.code ) !== null && (
							<>{ codeMessage( issue.code ) } </>
						) }
						<code>{ issue.code }</code>
						{ issue.pointer !== '' && (
							<>
								{ ' ' }
								{ __( 'at', 'webhook-craft' ) }{ ' ' }
								<code>{ issue.pointer }</code>
							</>
						) }
					</li>
				) ) }
			</ul>
		</Notice>
	);
}
