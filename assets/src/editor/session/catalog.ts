import type { ProductChoice } from '../model/nodes';
import { queryOf, request } from './api';
import {
	attributeOf,
	openAttributes,
	type ProductAttribute,
	type RawAttribute,
	storedAttributes,
} from './attributes';
import { ApiError } from './error';

export interface Product {
	id: number;
	/** 0 for a product that is no variation. */
	parentId: number;
	name: string;
	sku: string;
	/** With a decimal point, without currency; empty without a price. */
	price: string;
	type: string;
	isVirtual: boolean;
	isHidden: boolean;
	attributes: ProductAttribute[];
}

export interface Term {
	id: number;
	name: string;
	slug: string;
}

export interface Found< T > {
	items: T[];
	hasMore: boolean;
}

interface RawProduct {
	id: number;
	parent_id?: number;
	name?: string;
	sku?: string;
	price?: string;
	type?: string;
	virtual?: boolean;
	catalog_visibility?: string;
	status?: string;
	attributes?: RawAttribute[];
}

export type TermKind = 'category' | 'tag';

const PAGE = 20;
const MOST = 100;
const FIELDS =
	'id,parent_id,name,slug,sku,price,type,virtual,catalog_visibility,status,attributes';
const TERM_ROUTES: Record< TermKind, string > = {
	category: 'wc/v3/products/categories',
	tag: 'wc/v3/products/tags',
};

const productOf = ( raw: RawProduct, parent = '' ): Product => ( {
	id: raw.id,
	parentId: raw.parent_id ?? 0,
	// The names of the shop are HTML.
	name: plain( [ parent, raw.name ].filter( Boolean ).join( ' - ' ) ),
	sku: raw.sku ?? '',
	price: raw.price ?? '',
	type: raw.type ?? ( raw.parent_id ? 'variation' : 'simple' ),
	isVirtual: raw.virtual ?? false,
	isHidden: raw.catalog_visibility === 'hidden',
	attributes: ( raw.attributes ?? [] ).map( ( attribute ) => ( {
		...attributeOf( attribute ),
		name: plain( attribute.name ),
	} ) ),
} );

function plain( html: string ): string {
	return (
		new DOMParser().parseFromString( html, 'text/html' ).body.textContent ??
		''
	);
}

/** Products and terms of the shop by ID. They are read in lists as soon as somebody asks for them. */
export class Catalog {
	private readonly products = new Map< number, Product | null >();
	private readonly terms = new Map< string, Term | null >();
	private readonly listeners = new Set< () => void >();
	/** What was asked for, so that a failed request is not repeated with every drawing. */
	private readonly asked = new Set< string >();
	private readonly wanted = {
		product: new Set< number >(),
		category: new Set< number >(),
		tag: new Set< number >(),
	};
	/** Names by slug, by the ID of the attribute. */
	private readonly values = new Map<
		string,
		Promise< Record< string, string > >
	>();
	private timer: ReturnType< typeof setTimeout > | undefined;
	private version = 0;

	readonly subscribe = ( listener: () => void ) => {
		this.listeners.add( listener );
		return () => {
			this.listeners.delete( listener );
		};
	};

	readonly read = () => this.version;

	/**
	 * A product, null when there is none. Undefined until it is known; the listeners hear of it then.
	 *
	 * @param id Of a product or variation.
	 */
	product( id: number ): Product | null | undefined {
		if ( id > 0 ) {
			this.want( 'product', id, this.products.has( id ) );
		}

		return this.products.get( id );
	}

	term( kind: TermKind, id: number ): Term | null | undefined {
		const key = `${ kind }/${ id }`;
		this.want( kind, id, this.terms.has( key ) );
		return this.terms.get( key );
	}

	readonly productName = ( id: number ): string => {
		const product = this.product( id );
		return product?.name ? product.name : `#${ id }`;
	};

	/**
	 * The name of what a target means.
	 *
	 * @param kind Property of the target.
	 * @param id
	 */
	readonly targetName = ( kind: string, id: number ): string =>
		kind === 'category' || kind === 'tag'
			? ( this.term( kind, id )?.name ?? `#${ id }` )
			: this.productName( id );

	/**
	 * Products and variations whose name or SKU has the words, or the one with the ID. Hidden ones, too.
	 *
	 * @param text   What somebody entered.
	 * @param page   From 1.
	 * @param signal Ends the request.
	 */
	readonly search = async (
		text: string,
		page: number,
		signal: AbortSignal
	): Promise< Found< Product > > => {
		const words = text.trim();
		const isId = page === 1 && /^[1-9][0-9]*$/.test( words );
		const [ raw, exact ] = await Promise.all( [
			request< RawProduct[] >(
				'wc/v3/products' +
					queryOf( {
						search_name_or_sku: words,
						per_page: PAGE,
						page,
						orderby: 'title',
						order: 'asc',
						_fields: FIELDS,
					} ),
				undefined,
				{ signal }
			),
			isId ? this.exact( Number( words ), signal ) : null,
		] );
		const items = raw.map( ( product ) => productOf( product ) );

		return this.remember( {
			items:
				exact && ! items.some( ( { id } ) => id === exact.id )
					? [ exact, ...items ]
					: items,
			hasMore: raw.length === PAGE,
		} );
	};

	/**
	 * @param parent  Variable product.
	 * @param page    From 1.
	 * @param signal  Ends the request.
	 * @param perPage
	 */
	readonly variations = async (
		parent: Product,
		page: number,
		signal: AbortSignal,
		perPage = PAGE
	): Promise< Found< Product > > => {
		const raw = await request< RawProduct[] >(
			`wc/v3/products/${ parent.id }/variations` +
				queryOf( {
					per_page: perPage,
					page,
					orderby: 'menu_order',
					order: 'asc',
					_fields: FIELDS,
				} ),
			undefined,
			{ signal }
		);

		return this.remember( {
			items: raw.map( ( variation ) => ( {
				...productOf( variation, parent.name ),
				parentId: parent.id,
				isHidden: parent.isHidden,
			} ) ),
			hasMore: raw.length === perPage,
		} );
	};

	readonly searchTerms = async (
		kind: TermKind,
		text: string,
		page: number,
		signal: AbortSignal
	): Promise< Found< Term > > => {
		const raw = await request< Term[] >(
			TERM_ROUTES[ kind ] +
				queryOf( {
					search: text.trim(),
					per_page: PAGE,
					page,
					_fields: 'id,name,slug',
				} ),
			undefined,
			{ signal }
		);
		const items = raw.map( ( term ) => ( {
			...term,
			name: plain( term.name ),
		} ) );
		items.forEach( ( term ) =>
			this.terms.set( `${ kind }/${ term.id }`, term )
		);
		this.changed();

		return { items, hasMore: raw.length === PAGE };
	};

	/**
	 * The values of an attribute as a definition stores them, with their names.
	 *
	 * @param attribute
	 * @param attribute.id
	 * @param names        Of the values that are wanted.
	 */
	async valuesOf(
		{ id }: ProductAttribute,
		names: readonly string[]
	): Promise< Record< string, string > > {
		if ( id === 0 ) {
			return Object.fromEntries(
				names.map( ( name ) => [ name, name ] )
			);
		}

		const key = [ id, ...names ].join( '\n' );
		let values = this.values.get( key );

		if ( ! values ) {
			values = this.termsNamed( id, new Set( names ) );
			this.values.set( key, values );
			// The next question asks again.
			values.catch( () => this.values.delete( key ) );
		}

		return values;
	}

	/**
	 * Values that a variation has, by the name of the attribute in a definition.
	 *
	 * @param product
	 */
	async settledAttributes(
		product: Product
	): Promise< Record< string, string > > {
		const settled = product.attributes.filter( ( { option } ) => option );
		const values = await Promise.all(
			settled.map( async ( attribute ) => {
				const [ value ] = Object.keys(
					await this.valuesOf( attribute, [ attribute.option ] )
				);
				return [ attribute.axis, value ?? attribute.option ];
			} )
		);

		return Object.fromEntries( values );
	}

	/**
	 * What a definition says about a product that somebody picked.
	 *
	 * @param product
	 */
	readonly choiceOf = async (
		product: Product
	): Promise< ProductChoice > => {
		const { id, parentId, isVirtual } = product;

		if ( parentId === 0 ) {
			return { productId: id, isVirtual };
		}

		const parent =
			this.products.get( parentId ) ?? ( await this.exact( parentId ) );

		return {
			productId: parentId,
			variationId: id,
			attributes: storedAttributes(
				await this.settledAttributes( product ),
				openAttributes(
					parent?.attributes ?? [],
					product.attributes
				).map( ( { axis } ) => axis )
			),
			isVirtual,
		};
	};

	private async termsNamed(
		attribute: number,
		names: Set< string >
	): Promise< Record< string, string > > {
		const found: Record< string, string > = {};

		for ( let page = 1; ; page++ ) {
			const terms = await request< Term[] >(
				`wc/v3/products/attributes/${ attribute }/terms` +
					queryOf( {
						per_page: MOST,
						page,
						_fields: 'id,name,slug',
					} )
			);

			for ( const { name, slug } of terms ) {
				if ( names.has( name ) ) {
					found[ slug ] = plain( name );
				}
			}

			if (
				terms.length < MOST ||
				Object.keys( found ).length === names.size
			) {
				return found;
			}
		}
	}

	private async exact(
		id: number,
		signal?: AbortSignal
	): Promise< Product | null > {
		try {
			return productOf(
				await request< RawProduct >(
					`wc/v3/products/${ id }${ queryOf( { _fields: FIELDS } ) }`,
					undefined,
					signal ? { signal } : {}
				)
			);
		} catch ( error ) {
			if ( error instanceof ApiError ) {
				return null;
			}

			throw error;
		}
	}

	private remember( found: Found< Product > ): Found< Product > {
		found.items.forEach( ( product ) =>
			this.products.set( product.id, product )
		);
		this.changed();
		return found;
	}

	private want(
		kind: keyof Catalog[ 'wanted' ],
		id: number,
		isKnown: boolean
	): void {
		const key = `${ kind }/${ id }`;

		if ( isKnown || this.asked.has( key ) ) {
			return;
		}

		this.asked.add( key );
		this.wanted[ kind ].add( id );
		this.timer ??= setTimeout( () => {
			this.timer = undefined;
			void this.load();
		}, 0 );
	}

	private async load(): Promise< void > {
		const take = ( kind: keyof Catalog[ 'wanted' ] ) => {
			const ids = [ ...this.wanted[ kind ] ];
			this.wanted[ kind ].clear();
			return Array.from(
				{ length: Math.ceil( ids.length / MOST ) },
				( _, part ) => ids.slice( part * MOST, ( part + 1 ) * MOST )
			);
		};

		// What fails stays unknown; its ID is shown in place of the name.
		await Promise.allSettled( [
			...take( 'product' ).map( ( ids ) => this.loadProducts( ids ) ),
			...( [ 'category', 'tag' ] as const ).flatMap( ( kind ) =>
				take( kind ).map( ( ids ) => this.loadTerms( kind, ids ) )
			),
		] );
		this.changed();
	}

	private async loadProducts( ids: number[] ): Promise< void > {
		const raw = await byIds< RawProduct >( 'wc/v3/products', ids );
		const found = new Set( raw.map( ( { id } ) => id ) );
		const others = ids.filter( ( id ) => ! found.has( id ) );
		const variations =
			others.length > 0
				? await byIds< RawProduct >( 'wc/v3/variations', others )
				: [];
		const known = new Map(
			raw.map( ( product ) => [ product.id, productOf( product ) ] )
		);
		const parents = [
			...new Set(
				variations.map( ( { parent_id: parent = 0 } ) => parent )
			),
		].filter( ( id ) => ! known.has( id ) && ! this.products.get( id ) );

		if ( parents.length > 0 ) {
			for ( const product of await byIds< RawProduct >(
				'wc/v3/products',
				parents
			) ) {
				known.set( product.id, productOf( product ) );
			}
		}

		for ( const variation of variations ) {
			const parent =
				known.get( variation.parent_id ?? 0 ) ??
				this.products.get( variation.parent_id ?? 0 );
			known.set( variation.id, productOf( variation, parent?.name ) );
		}

		ids.forEach( ( id ) =>
			this.products.set( id, known.get( id ) ?? null )
		);
		known.forEach( ( product, id ) => this.products.set( id, product ) );
	}

	private async loadTerms( kind: TermKind, ids: number[] ): Promise< void > {
		const found = new Map(
			( await byIds< Term >( TERM_ROUTES[ kind ], ids ) ).map(
				( term ) => [ term.id, { ...term, name: plain( term.name ) } ]
			)
		);
		ids.forEach( ( id ) =>
			this.terms.set( `${ kind }/${ id }`, found.get( id ) ?? null )
		);
	}

	private changed(): void {
		this.version++;
		this.listeners.forEach( ( listener ) => listener() );
	}
}

/**
 * What a list route has for these IDs.
 *
 * @param route Of WooCommerce.
 * @param ids   At most a hundred.
 */
const byIds = < T >( route: string, ids: number[] ) =>
	request< T[] >(
		route +
			queryOf( {
				include: ids.join( ',' ),
				per_page: MOST,
				_fields: FIELDS,
			} )
	);
