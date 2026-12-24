export type Json = string | number | boolean | null | Json[] | JsonObject;

export interface JsonObject {
	[ key: string ]: Json;
}

/** Stands for a number that would not survive a round trip through JavaScript, such as 1.50 or a very long one. */
const KEPT = '\uE000number:';
const TOKENS = /"(?:[^"\\]|\\.)*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/g;
const KEPT_TOKENS = new RegExp( `"${ KEPT }(-?[0-9.eE+-]+)"`, 'g' );

/**
 * Read a document. Numbers that JavaScript would write differently come back as text, which no field of the editor
 * takes for a number, and are written as they were.
 *
 * @param  text JSON.
 * @throws {SyntaxError} When it is not JSON.
 */
export function parseJson( text: string ): Json {
	return JSON.parse(
		text.replace( TOKENS, ( token ) =>
			token.startsWith( '"' ) || String( Number( token ) ) === token
				? token
				: JSON.stringify( KEPT + token )
		)
	);
}

export function printJson( value: Json ): string {
	return JSON.stringify( value ).replace( KEPT_TOKENS, '$1' );
}

export function isObject( value: Json | undefined ): value is JsonObject {
	return (
		typeof value === 'object' && value !== null && ! Array.isArray( value )
	);
}

const NOTHING: JsonObject = Object.freeze( {} );

export function objectAt(
	value: JsonObject | undefined,
	key: string
): JsonObject {
	const found = value?.[ key ];
	return isObject( found ) ? found : NOTHING;
}

/**
 * The objects of a list, by their position in the document. Anything else in the list is an empty object.
 *
 * @param value Of the document.
 * @param key   Whose list.
 */
export function objectsAt(
	value: JsonObject | undefined,
	key: string
): JsonObject[] {
	return listAt( value, key ).map( ( item ) =>
		isObject( item ) ? item : NOTHING
	);
}

export function listAt( value: JsonObject | undefined, key: string ): Json[] {
	const found = value?.[ key ];
	return Array.isArray( found ) ? found : [];
}

export function textAt( value: JsonObject | undefined, key: string ): string {
	const found = value?.[ key ];
	return typeof found === 'string' ? found : '';
}

export function numberAt(
	value: JsonObject | undefined,
	key: string
): number | undefined {
	const found = value?.[ key ];
	return typeof found === 'number' ? found : undefined;
}

export function flagAt(
	value: JsonObject | undefined,
	key: string,
	fallback = false
): boolean {
	const found = value?.[ key ];
	return typeof found === 'boolean' ? found : fallback;
}

/**
 * A copy with other members. `undefined` removes one; all others stay as and where they are.
 *
 * @param value   Not changed.
 * @param members New values.
 */
export function withMembers(
	value: JsonObject,
	members: Record< string, Json | undefined >
): JsonObject {
	const next = { ...value };

	for ( const [ key, member ] of Object.entries( members ) ) {
		if ( member === undefined ) {
			delete next[ key ];
		} else {
			next[ key ] = member;
		}
	}

	return next;
}

/**
 * A copy of a list with another item at one place. `undefined` takes it out.
 *
 * @param list  Not changed.
 * @param index Of the item.
 * @param item  Its replacement.
 */
export function withItem< T >(
	list: readonly T[],
	index: number,
	item: T | undefined
): T[] {
	return item === undefined
		? list.filter( ( _, at ) => at !== index )
		: list.map( ( old, at ) => ( at === index ? item : old ) );
}

export function insertItem< T >(
	list: readonly T[],
	index: number,
	item: T
): T[] {
	return [ ...list.slice( 0, index ), item, ...list.slice( index ) ];
}

/**
 * A copy with an item in another place. Out of range, nothing moves.
 *
 * @param list Not changed.
 * @param from Where the item is.
 * @param to   Where it goes.
 */
export function moveItem< T >(
	list: readonly T[],
	from: number,
	to: number
): readonly T[] {
	const item = list[ from ];

	return item === undefined || to < 0 || to >= list.length || from === to
		? list
		: insertItem( withItem( list, from, undefined ), to, item );
}
