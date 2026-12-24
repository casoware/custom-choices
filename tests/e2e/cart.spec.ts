import type { Page } from '@playwright/test';
import { CartPage, CARTS, type CartKind } from './carts';
import {
	button,
	chooseCable,
	chooseFinish,
	groups,
	openCable,
	rows,
} from './shopper';
import { expect, test, type Store } from './store';

/*
 * The controls that the two cart pages of WooCommerce have for a row, used on the rows of a group. Both pages run in
 * both themes. The mat is an ordinary product beside the group and never changes. The amounts are those of C01 and C02
 * for two and for three cables.
 */

const MAT = '900';
const TWO = [ '7600', '1800', '600', '500', '1620' ];
const THREE = [ '11400', '2700', '900', '500', '1620' ];
// Without the adapter there is no discount on the cable.
const THREE_WITHOUT_ADAPTER = [ '12000', '2700', '900', '500' ];

async function fillCart(
	page: Page,
	store: Store,
	cart: CartKind
): Promise< string > {
	await store.useCheckout( cart );
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$121.20'
	);
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
	await page.goto( '/?add-to-cart=850' );
	expect( await rows( page ) ).toEqual( [ ...TWO, MAT ] );
	await page.goto( cart === 'classic' ? '/classic-cart/' : '/cart/' );
	return ( await groups( page ) )[ 0 ]?.id as string;
}

// What comes back is put after the rows that stayed.
const sorted = ( amounts: string[] ) => [ ...amounts ].sort();

const expectRows = ( page: Page, expected: string[] ) =>
	expect.poll( () => rows( page ) ).toEqual( expected );

/**
 * The same group, complete and ready to be paid for.
 *
 * @param page
 * @param id
 * @param subtotal
 */
async function expectGroup(
	page: Page,
	id: string,
	subtotal: number
): Promise< void > {
	expect( await groups( page ) ).toMatchObject( [
		{ id, state: 'ok', subtotal },
	] );
}

const PARTS = [ 'Len Long', 'Sleeve Blk', 'Label Set', 'Adapter' ];

for ( const kind of CARTS ) {
	test( `${ kind } cart: quantity, remove and undo keep a group together`, async ( {
		page,
		store,
	} ) => {
		const id = await fillCart( page, store, kind );
		const cart = new CartPage( page, kind );

		// The quantity of the main product is the quantity of the group. A part has none of its own.
		await cart.change( cart.row( 'Cab' ), 3 );
		await expectRows( page, [ ...THREE, MAT ] );
		await expect
			.poll( () => cart.units( cart.row( 'Sleeve Blk' ) ) )
			.toBe( 3 );
		await expectGroup( page, id, 17120 );

		for ( const part of PARTS ) {
			await expect(
				cart.row( part ).locator( 'input:not([readonly])' )
			).toHaveCount( 0 );
		}

		// The adapter was the choice of the shopper: it can go, and come back. The length is required.
		await expect( cart.remover( cart.row( 'Len Long' ) ) ).toHaveCount( 0 );
		await cart.remover( cart.row( 'Adapter' ) ).click();
		await expectRows( page, [ ...THREE_WITHOUT_ADAPTER, MAT ] );
		await expectGroup( page, id, 16100 );
		// The shop knows before the page does.
		await expect( cart.message( 'Adapter' ) ).toBeVisible();
		await cart.undo().click();
		await expect( cart.row( 'Adapter' ) ).toBeVisible();
		expect( sorted( await rows( page ) ) ).toEqual(
			sorted( [ ...THREE, MAT ] )
		);
		await expectGroup( page, id, 17120 );

		await cart.remover( cart.row( 'Cab' ) ).click();
		await expectRows( page, [ MAT ] );
		expect( await groups( page ) ).toEqual( [] );
		await expect( cart.rows() ).toHaveCount( 1 );
		await expect( cart.message( 'Cab' ) ).toBeVisible();
		await cart.undo().click();
		await expect( cart.row( 'Cab' ) ).toBeVisible();
		expect( await cart.units( cart.row( 'Cab' ) ) ).toBe( 3 );
		expect( sorted( await rows( page ) ) ).toEqual(
			sorted( [ ...THREE, MAT ] )
		);
		await expectGroup( page, id, 17120 );
	} );
}
