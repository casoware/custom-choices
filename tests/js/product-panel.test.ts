import { describe, expect, it } from 'vitest';
import type { JsonObject } from '../../assets/src/editor/model/json';
import {
	type Change,
	consequencesOf,
	type Facts,
	type UsedPlace,
} from '../../assets/src/product-panel/consequences';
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

const facts: Facts = {
	mode: 'component_only',
	isPublished: true,
	hasPrice: true,
	hasSku: true,
	type: 'simple',
	countsStock: true,
	isGone: false,
};
const change = ( after: Partial< Facts >, before = facts ): Change => ( {
	before,
	after: { ...before, ...after },
} );
const use = { title: 'Cable', url: '', hosts: [ 'Cab' ] };
const place: UsedPlace = {
	label: 'Sleeve',
	variationId: null,
	link: 'linked',
	mode: '',
	hasOwnSku: false,
};
const reasons = (
	product: Change,
	variation?: Change,
	at: Partial< UsedPlace > = {}
) =>
	consequencesOf(
		{
			parts: [ { ...use, places: [ { ...place, ...at } ] } ],
			hosts: [],
			more: false,
		},
		product,
		new Map( variation ? [ [ 7, variation ] ] : [] )
	).flatMap( ( found ) => found.reasons );

describe( 'a warning before a product is saved', () => {
	it.each< [ Partial< Facts >, string[] ] >( [
		[ {}, [] ],
		[ { mode: 'both' }, [] ],
		[ { mode: 'retail' }, [ 'mode' ] ],
		[ { mode: '' }, [ 'mode' ] ],
		[ { isPublished: false }, [ 'status' ] ],
		[ { hasPrice: false, hasSku: false }, [ 'price', 'sku' ] ],
		[ { type: 'external' }, [ 'type' ] ],
		[ { countsStock: false }, [ 'stock' ] ],
		[ { isGone: true, hasPrice: false }, [ 'gone' ] ],
	] )( 'of %o says %o', ( after, expected ) => {
		expect( reasons( change( after ) ) ).toEqual( expected );
	} );

	it( 'does not repeat what was wrong before', () => {
		const broken = { ...facts, mode: 'retail', hasPrice: false };
		expect( reasons( change( {}, broken ) ) ).toEqual( [] );
	} );

	it( 'counts an item of its own only where it is offered as one', () => {
		const closing = change( {}, { ...facts, mode: 'both' } );
		closing.after.mode = 'component_only';
		expect( reasons( closing ) ).toEqual( [] );
		// Where the shopper may decide, it is still sold with the main product.
		expect( reasons( closing, undefined, { link: 'shopper' } ) ).toEqual(
			[]
		);
		expect(
			reasons( closing, undefined, { link: 'independent' } )
		).toEqual( [ 'alone' ] );
	} );

	it( 'follows a variation and its product', () => {
		const product = { ...facts, type: 'variable', hasPrice: false };
		const variation = { ...facts, mode: '', type: 'variation' };
		const at = { variationId: 7, hasOwnSku: true };
		const same = change( {}, product );
		const noSku = change( { hasSku: false }, product );

		expect(
			reasons( same, change( { mode: 'retail' }, variation ), at )
		).toEqual( [ 'mode' ] );
		// Without the form of the variation on the screen.
		expect(
			reasons( change( { mode: 'retail' }, product ), undefined, at )
		).toEqual( [ 'mode' ] );
		expect( reasons( noSku, undefined, at ) ).toEqual( [] );
		expect(
			reasons( noSku, change( { hasSku: false }, variation ), at )
		).toEqual( [ 'sku' ] );
		// Another variation than the one that is needed.
		expect(
			reasons( same, change( { isGone: true }, variation ), {
				variationId: 8,
			} )
		).toEqual( [] );
	} );

	it( 'names definitions that give choices to a product without a SKU', () => {
		const uses = { parts: [], hosts: [ use ], more: false };
		expect(
			consequencesOf( uses, change( { hasSku: false } ), new Map() )
		).toEqual( [ { use, places: [], reasons: [ 'sku' ] } ] );
		expect(
			consequencesOf( uses, change( { hasPrice: false } ), new Map() )
		).toEqual( [] );
	} );
} );
