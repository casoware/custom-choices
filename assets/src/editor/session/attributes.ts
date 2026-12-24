import type { JsonObject } from '../model/json';

/** As WooCommerce answers. */
export interface RawAttribute {
	/** 0 for an attribute of this product alone. */
	id: number;
	name: string;
	slug?: string;
	variation?: boolean;
	options?: string[];
	option?: string;
}

export interface ProductAttribute {
	/** 0 for an attribute of this product alone. */
	id: number;
	/** The name in a definition, such as `pa_finish`. */
	axis: string;
	name: string;
	/** Whether variations differ in it. */
	variation: boolean;
	/** Names of the values. */
	options: string[];
	/** The value of a variation, empty when it is open. */
	option: string;
}

/** Letters that are not a letter with a mark. */
const LETTERS: Record< string, string > = {
	ß: 's',
	æ: 'ae',
	œ: 'oe',
	ø: 'o',
	ł: 'l',
	đ: 'd',
};

/**
 * The name of an attribute in a definition. It is the one that WordPress makes of the text a merchant entered.
 *
 * @param name Such as `pa_finish` or `Gift wrap`.
 */
export const axisOf = ( name: string ): string =>
	name
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[ßæœøłđ]/g, ( sign ) => LETTERS[ sign ] ?? sign )
		.replace( /[./]/g, '-' )
		.replace( /%(?![0-9a-f]{2})/g, '' )
		.replace( /[\u0021-\u007f]/g, ( sign ) =>
			/[a-z0-9_%-]/.test( sign ) ? sign : ''
		)
		.trim()
		.replace( /\s+/g, '-' )
		.replace( /-+/g, '-' )
		.replace( /^-|-$/g, '' )
		.replace( /[^\u0021-\u007f]+/g, ( signs ) =>
			encodeURIComponent( signs ).toLowerCase()
		);

export const attributeOf = ( raw: RawAttribute ): ProductAttribute => ( {
	id: raw.id,
	axis: axisOf( raw.slug || raw.name ),
	name: raw.name,
	variation: raw.variation ?? false,
	options: raw.options ?? [],
	option: raw.option ?? '',
} );

/**
 * Attributes of a product that its variation leaves open.
 *
 * @param parent    Attributes of the variable product.
 * @param variation Those of the variation.
 */
export function openAttributes(
	parent: readonly ProductAttribute[],
	variation: readonly ProductAttribute[]
): ProductAttribute[] {
	const settled = new Set(
		variation.filter( ( { option } ) => option ).map( ( { axis } ) => axis )
	);

	return parent.filter(
		( attribute ) => attribute.variation && ! settled.has( attribute.axis )
	);
}

/**
 * The attributes that a definition stores for a variation: every one that it has, and a question for each open one.
 *
 * @param settled Values by axis.
 * @param open    Axes.
 */
export const storedAttributes = (
	settled: Record< string, string >,
	open: readonly string[]
): JsonObject => ( {
	...settled,
	...Object.fromEntries( open.map( ( axis ) => [ axis, { ask: true } ] ) ),
} );
