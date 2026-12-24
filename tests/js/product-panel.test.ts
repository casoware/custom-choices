import { describe, expect, it } from 'vitest';
import type { JsonObject } from '../../assets/src/editor/model/json';
import {
	mentionOf,
	onlyFor,
	withProduct,
} from '../../assets/src/product-panel/usage';

const include: JsonObject[] = [
	{ category: 5 },
	{ productId: 8, variationId: 9 },
];
const document: JsonObject = {
	id: 'd_1',
	targets: { include, exclude: [ { productId: 7 } ] },
	nodes: [],
};

describe( 'a product and the targets of a definition', () => {
	it( 'is mentioned only by its own ID alone', () => {
		expect( mentionOf( document, 7 ) ).toBe( 'excluded' );
		expect( mentionOf( document, 8 ) ).toBe( 'none' );
		expect( mentionOf( withProduct( document, 8 ), 8 ) ).toBe( 'included' );
		expect( mentionOf( {}, 8 ) ).toBe( 'none' );
	} );

	it( 'is added after the others', () => {
		expect( withProduct( document, 8 ).targets ).toEqual( {
			include: [ ...include, { productId: 8 } ],
			exclude: [ { productId: 7 } ],
		} );
	} );

	it( 'gets a copy for itself', () => {
		expect( onlyFor( document, 8 ) ).toEqual( {
			...document,
			targets: { include: [ { productId: 8 } ], exclude: [] },
		} );
	} );
} );
