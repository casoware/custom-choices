export const NAMESPACE = 'casoware-custom-choices';

interface About {
	groupId?: string | null;
	path?: string | null;
	removable?: boolean | null;
	/** Key of the row that shows this one as a choice. */
	shownIn?: string | null;
}

/** The part of a cart of the Store API that this script reads. */
export interface Cart {
	items: {
		key: string;
		name: string;
		quantity: number;
		extensions: Record< string, unknown >;
	}[];
}

export interface Removed {
	group: string;
	/** Of the product, as WooCommerce writes it: with entities, perhaps with markup. */
	name: string;
}

const HOST = 'host';

/**
 * What the shop says about a row. Nothing for an ordinary one.
 *
 * @param extensions Of the item.
 */
function about( extensions: Record< string, unknown > ): About {
	const data = extensions[ NAMESPACE ];
	return data && ! Array.isArray( data ) ? ( data as About ) : {};
}

/**
 * The classes that make the rows of a group look like one.
 *
 * @param value      Of others.
 * @param extensions Of the item.
 */
export function rowClass(
	value: string,
	extensions: Record< string, unknown >
): string {
	const { path, shownIn } = about( extensions );

	if ( ! path ) {
		return value;
	}

	const own = path === HOST ? 'host' : 'part';

	return [ value, `cwchoice-${ shownIn ? 'hidden' : own }` ]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * Whether the blocks may tell the shopper that something became of a row. Nobody knows a row that is not shown.
 *
 * @param value           Of others.
 * @param item            Of the cart.
 * @param item.extensions
 */
export const isTold = (
	value: boolean,
	{ extensions }: { extensions: Record< string, unknown > }
): boolean => value && ! about( extensions ).shownIn;

/**
 * Whether a row can be taken out of the cart by itself. The server decides it, here and when somebody tries.
 *
 * @param value      Of others.
 * @param extensions Of the item.
 */
export function canRemove(
	value: boolean,
	extensions: Record< string, unknown >
): boolean {
	return value && about( extensions ).removable !== false;
}

interface Group {
	name: string;
	quantity: number;
	parts: Map< string, string >;
}

function groupsOf( { items }: Cart ): Map< string, Group > {
	const groups = new Map< string, Group >();

	for ( const { name, quantity, extensions } of items ) {
		const { groupId, path, shownIn } = about( extensions );

		if ( ! groupId || ! path || shownIn ) {
			continue;
		}

		const group = groups.get( groupId ) ?? {
			name,
			quantity: 0,
			parts: new Map(),
		};
		group.parts.set( path, name );

		if ( path === HOST ) {
			group.name = name;
			group.quantity = quantity;
		}

		groups.set( groupId, group );
	}

	return groups;
}

/**
 * What the shopper took out of the cart and can have back: a group, or a product that was chosen in it. Another
 * quantity can leave out products, too; that is no removal.
 *
 * @param before
 * @param after
 */
export function removedBetween( before: Cart, after: Cart ): Removed | null {
	const now = groupsOf( after );

	for ( const [ id, { name, quantity, parts } ] of groupsOf( before ) ) {
		const group = now.get( id );

		if ( ! group ) {
			// Without its main product a group cannot come back.
			return parts.has( HOST ) ? { group: id, name } : null;
		}

		for ( const [ path, part ] of parts ) {
			if ( group.quantity === quantity && ! group.parts.has( path ) ) {
				return { group: id, name: part };
			}
		}
	}

	return null;
}
