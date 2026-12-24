import type { ProductChoice } from '../model/nodes';
import { queryOf, request } from './api';
import { type ProductAttribute, storedAttributes } from './attributes';

/** As the routes for products tell it. */
export interface Product {
	id: number;
	/** 0 for a product that is no variation. */
	parentId: number;
	type: string;
	name: string;
	/** The own one, or the one of the parent. */
	sku: string;
	/** Whether a variation has it itself and not from its product. */
	isOwnSku: boolean;
	/** Of the post, such as `publish`. */
	status: string;
	isHidden: boolean;
	isVirtual: boolean;
	/** Null without a price, and for a product with variations. */
	price: { minor: number; text: string } | null;
	stock: {
		status: string;
		/** Null when units are not counted. */
		quantity: number | null;
	};
	attributes: ProductAttribute[];
	/** What keeps it from being a part. */
	problems: { error: string; message: string }[];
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

interface ProductsAnswer {
	items: Product[];
	pages: number;
}

/** What somebody enters for a new part. */
export interface NewPart {
	kind: 'part' | 'service';
	name: string;
	sku: string;
	/** With a decimal point; empty for none. */
	price: string;
	publish: boolean;
	taxClass: string;
}

export type TermKind = 'category' | 'tag';

const PAGE = 20;
const MOST = 100;
const PRODUCTS = 'casoware-custom-choices/v1/products';
const TERM_ROUTES: Record< TermKind, string > = {
	category: 'wc/v3/products/categories',
	tag: 'wc/v3/products/tags',
};

/**
 * The names of terms are HTML.
 *
 * @param html
 */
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
	 * Products and variations that have the words, or the one with the ID. Hidden ones and drafts, too.
	 *
	 * @param text   What somebody entered.
	 * @param page   From 1.
	 * @param signal Ends the request.
	 */
	readonly search = ( text: string, page: number, signal: AbortSignal ) =>
		this.find( { search: text.trim(), perPage: PAGE, page }, signal );

	/**
	 * @param parent  Variable product.
	 * @param page    From 1.
	 * @param signal  Ends the request.
	 * @param perPage
	 */
	readonly variations = (
		parent: Product,
		page: number,
		signal: AbortSignal,
		perPage = PAGE
	) => this.find( { parent: parent.id, perPage, page }, signal );

	/**
	 * Create a hidden product that is sold only as a part.
	 *
	 * @param part
	 */
	readonly create = async ( part: NewPart ): Promise< Product > => {
		const product = await request< Product >( PRODUCTS, part );
		this.remember( [ product ] );
		return product;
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

	private async find(
		query: Record< string, string | number >,
		signal?: AbortSignal
	): Promise< Found< Product > > {
		const { items, pages } = await request< ProductsAnswer >(
			`${ PRODUCTS }/search${ queryOf( query ) }`,
			undefined,
			signal ? { signal } : {}
		);
		this.remember( items );

		return { items, hasMore: Number( query.page ) < pages };
	}

	private remember( products: Product[] ): void {
		products.forEach( ( product ) =>
			this.products.set( product.id, product )
		);
		this.changed();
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
		const { items } = await this.find( {
			ids: ids.join( ',' ),
			perPage: MOST,
		} );
		const found = new Set( items.map( ( { id } ) => id ) );
		ids.filter( ( id ) => ! found.has( id ) ).forEach( ( id ) =>
			this.products.set( id, null )
		);
	}

	private async loadTerms( kind: TermKind, ids: number[] ): Promise< void > {
		const terms = await request< Term[] >(
			TERM_ROUTES[ kind ] +
				queryOf( {
					include: ids.join( ',' ),
					per_page: MOST,
					_fields: 'id,name,slug',
				} )
		);
		const found = new Map(
			terms.map( ( term ) => [
				term.id,
				{ ...term, name: plain( term.name ) },
			] )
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
 * What a definition says about a product that somebody picked.
 *
 * @param product
 */
export const choiceOf = ( product: Product ): ProductChoice =>
	product.parentId === 0
		? { productId: product.id, isVirtual: product.isVirtual }
		: {
				productId: product.parentId,
				variationId: product.id,
				attributes: storedAttributes( product.attributes ),
				isVirtual: product.isVirtual,
			};
