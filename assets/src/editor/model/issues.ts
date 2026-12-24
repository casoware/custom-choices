import { type Json, type JsonObject, objectAt, objectsAt } from './json';
import { concreteId } from './nodes';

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
 * Where a product stands that the shop refuses. The server names the node or the role that offers it.
 *
 * @param document  That was checked.
 * @param name      ID of a node, or role of a binding.
 * @param productId Of the product or variation.
 * @return Null for a product that has the choices itself.
 */
export function pathOfPart(
	document: JsonObject,
	name: string,
	productId: number
): string | null {
	for ( const [ index, node ] of objectsAt( document, 'nodes' ).entries() ) {
		const at = `nodes/${ index }`;
		const offered = objectsAt(
			objectAt( node, 'source' ),
			'products'
		).findIndex( ( product ) => concreteId( product ) === productId );

		if ( node.id === name ) {
			return offered < 0 ? at : `${ at }/source/products/${ offered }`;
		}

		const holders: [ string, JsonObject ][] = [
			[ at, node ],
			...objectsAt( node, 'options' ).map(
				( option, place ): [ string, JsonObject ] => [
					`${ at }/options/${ place }`,
					option,
				]
			),
		];

		for ( const [ path, holder ] of holders ) {
			const binding = objectsAt( holder, 'bindings' ).findIndex(
				( { role } ) => role === name
			);

			if ( binding >= 0 ) {
				return `${ path }/bindings/${ binding }`;
			}
		}

		// A question inside a choice is not on the screen; its choice is.
		if ( pathOfPart( { nodes: node.children ?? [] }, name, productId ) ) {
			return at;
		}
	}

	return null;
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
