import { type Json, type JsonObject, objectsAt } from './json';

/** What is shown beside the outline when a place is chosen. */
export type Place =
	| { kind: 'targets' }
	| { kind: 'node'; index: number }
	| { kind: 'rule'; index: number }
	| { kind: 'translations' }
	| { kind: 'settings' };

/**
 * The place that an issue is about. Paths that name no part of a document are about the whole.
 *
 * @param path Of the issue, such as `nodes/2/options/0/id`.
 */
export function placeOf( path: string ): Place {
	const [ section, position ] = path.split( '/' );
	const index = Number( position );
	const isListed = position !== undefined && Number.isInteger( index );

	if ( section === 'nodes' && isListed ) {
		return { kind: 'node', index };
	}

	if ( section === 'rules' && isListed ) {
		return { kind: 'rule', index };
	}

	if ( section === 'targets' || section === 'replaces' ) {
		return { kind: 'targets' };
	}

	return section === 'translations'
		? { kind: 'translations' }
		: { kind: 'settings' };
}

/**
 * Whether an issue is still about the same node or rule. After an edit another one can have its position.
 *
 * @param path    Of the issue.
 * @param checked The document that it is about.
 * @param present The document now.
 */
export function isPresent(
	path: string,
	checked: JsonObject,
	present: JsonObject
): boolean {
	const [ section = '', position ] = path.split( '/' );

	if ( ! [ 'nodes', 'rules' ].includes( section ) || ! position ) {
		return true;
	}

	const idOf = ( document: JsonObject ): Json | undefined =>
		objectsAt( document, section )[ Number( position ) ]?.id;

	return idOf( checked ) === idOf( present );
}

/**
 * The deepest of the fields on the screen that an issue belongs to.
 *
 * @param path   Of the issue.
 * @param fields Paths on the screen.
 */
export function fieldOf(
	path: string,
	fields: Iterable< string >
): string | null {
	let best: string | null = null;

	for ( const field of fields ) {
		if (
			( path === field || path.startsWith( `${ field }/` ) ) &&
			field.length > ( best?.length ?? -1 )
		) {
			best = field;
		}
	}

	return best;
}
