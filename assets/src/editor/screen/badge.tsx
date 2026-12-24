import { __ } from '@wordpress/i18n';
import { statusLabels } from '../labels';
import type { DefinitionHead } from '../session/api';

/**
 * Status and published revision.
 *
 * @param props
 * @param props.definition
 */
export function Badge( {
	definition: { status, publishedRevision, hasChanges },
}: {
	definition: DefinitionHead;
} ) {
	return (
		<span className={ `cwchoice-badge is-${ status }` }>
			{ [
				statusLabels()[ status ],
				publishedRevision,
				publishedRevision !== null && hasChanges
					? __( 'draft differs', 'casoware-custom-choices' )
					: null,
			]
				.filter( ( fact ) => fact !== null )
				.join( ' · ' ) }
		</span>
	);
}
