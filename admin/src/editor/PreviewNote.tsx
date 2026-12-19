/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { pointerOf, stepLabel, usePreviewMarks } from './trace';

/** Steps shown per row; a map or filter repeats a row's steps once per item. */
const SHOWN = 3;

/**
 * What the last preview recorded for one builder row, and whether it failed there. Nothing
 * shows until a preview has run on what is on screen.
 *
 * @param props       Props.
 * @param props.path  The row's builder path.
 * @param props.steps Which recorded steps to show.
 */
export function PreviewNote( {
	path,
	steps,
}: {
	path: string;
	steps: readonly string[];
} ) {
	const marks = usePreviewMarks();
	if ( marks === null ) {
		return null;
	}

	const pointer = pointerOf( path );
	const entries = marks
		.at( pointer )
		.filter( ( entry ) => steps.includes( entry.step ) );
	// A failure is marked on the row whose own place it names (a transformer's options belong
	// to the transformer).
	const errors = marks
		.errorsIn( pointer )
		.filter(
			( error ) =>
				error.pointer === pointer ||
				error.pointer === pointer + '/options' ||
				error.pointer.startsWith( pointer + '/options/' )
		);

	if ( entries.length === 0 && errors.length === 0 ) {
		return null;
	}

	const more = entries.length - SHOWN;

	return (
		<div className="webhook-craft-preview-note">
			{ errors.map( ( error, index ) => (
				<p key={ index } className="webhook-craft-preview-failed">
					{ sprintf(
						/* translators: %s: stable error code. */
						__( 'Preview failed here: %s', 'webhook-craft' ),
						error.code
					) }
				</p>
			) ) }
			{ entries.length > 0 && (
				<p>
					{ sprintf(
						/* translators: %s: what the last preview recorded here. */
						__( 'Last preview: %s', 'webhook-craft' ),
						entries
							.slice( 0, SHOWN )
							.map( ( entry ) => stepLabel( entry ) )
							.join( '; ' )
					) }
				</p>
			) }
			{ more > 0 && (
				<p>
					{ sprintf(
						/* translators: %d: number of further steps. */
						_n(
							'And %d more step.',
							'And %d more steps.',
							more,
							'webhook-craft'
						),
						more
					) }
				</p>
			) }
		</div>
	);
}
