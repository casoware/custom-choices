import type { Status } from '../session/api';

/** What the list shows, which is also what the address says. */
export interface Query {
	status: Status | '';
	search: string;
	sku: string;
	field: string;
	/** IDs. 0 for none. */
	product: number;
	component: number;
	category: number;
	tag: number;
	page: number;
	orderby: 'title' | 'updated' | 'priority';
	order: 'asc' | 'desc';
}

const EMPTY: Query = {
	status: '',
	search: '',
	sku: '',
	field: '',
	product: 0,
	component: 0,
	category: 0,
	tag: 0,
	page: 1,
	orderby: 'updated',
	order: 'desc',
};

/**
 * WordPress uses `page` for the screen.
 * @param key
 */
const nameOf = ( key: string ) => ( key === 'page' ? 'paged' : key );

export function readQuery( address: string ): Query {
	const params = new URLSearchParams( address );
	const query: Record< string, string | number > = { ...EMPTY };

	for ( const [ key, empty ] of Object.entries( EMPTY ) ) {
		const value = params.get( nameOf( key ) );

		if ( value !== null ) {
			query[ key ] =
				typeof empty === 'number'
					? Math.max( 0, Number.parseInt( value, 10 ) || 0 )
					: value;
		}
	}

	return {
		...( query as unknown as Query ),
		page: Number( query.page ) || 1,
	};
}

/**
 * What differs from the plain list, for the address and for the server.
 *
 * @param query
 */
export const partsOf = ( query: Query ): Record< string, string | number > =>
	Object.fromEntries(
		Object.entries( query ).filter(
			( [ key, value ] ) => value !== EMPTY[ key as keyof Query ]
		)
	);

/**
 * For the address.
 *
 * @param query
 */
export const addressOf = ( query: Query ): Record< string, string > =>
	Object.fromEntries(
		Object.entries( partsOf( query ) ).map( ( [ key, value ] ) => [
			nameOf( key ),
			String( value ),
		] )
	);

/**
 * Whether something is left out by more than the status.
 *
 * @param query
 */
export const isFiltered = ( query: Query ) =>
	Object.keys( partsOf( query ) ).some(
		( key ) => ! [ 'status', 'page', 'orderby', 'order' ].includes( key )
	);
