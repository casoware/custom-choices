import type { Page } from '@playwright/test';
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
	cart: 'classic' | 'block'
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

test( 'shortcode cart: quantity, remove and undo keep a group together', async ( {
	page,
	store,
} ) => {
	const id = await fillCart( page, store, 'classic' );
	const cross = ( name: string ) =>
		page.getByRole( 'button', { name: `Remove ${ name } from cart` } );
	// The older pair gives every quantity the same name, so it is found through its row.
	const quantity = ( name: string ) =>
		page
			.getByRole( 'row' )
			.filter( { has: cross( name ) } )
			.getByRole( 'spinbutton' );
	const remove = ( name: string ) => cross( name ).click();
	const update = () =>
		page.getByRole( 'button', { name: 'Update cart' } ).click();
	// Block themes show the messages of WooCommerce in their own markup.
	const error = page.locator(
		'.woocommerce-error, .wc-block-components-notice-banner.is-error'
	);
	const undo = () => page.getByRole( 'link', { name: 'Undo?' } ).click();

	// The quantity of the main product is the quantity of the group.
	await quantity( 'Cab - Black' ).fill( '3' );
	await update();
	await expectRows( page, [ ...THREE, MAT ] );
	await expect( quantity( 'Sleeve Blk' ) ).toHaveValue( '3' );
	await expectGroup( page, id, 17120 );

	// A part has no quantity of its own.
	await quantity( 'Sleeve Blk' ).fill( '1' );
	await update();
	await expect( error ).toBeVisible();
	await expect( quantity( 'Sleeve Blk' ) ).toHaveValue( '3' );
	await expectRows( page, [ ...THREE, MAT ] );

	// The adapter was the choice of the shopper: it can go, and come back.
	await remove( 'Adapter' );
	await expectRows( page, [ ...THREE_WITHOUT_ADAPTER, MAT ] );
	await expectGroup( page, id, 16100 );
	await undo();
	await expect( quantity( 'Adapter' ) ).toHaveValue( '1' );
	expect( sorted( await rows( page ) ) ).toEqual(
		sorted( [ ...THREE, MAT ] )
	);
	await expectGroup( page, id, 17120 );

	// The length is required.
	await remove( 'Len Long' );
	await expect( error ).toBeVisible();
	await expect( quantity( 'Len Long' ) ).toHaveValue( '3' );
	await expectGroup( page, id, 17120 );

	await remove( 'Cab - Black' );
	await expectRows( page, [ MAT ] );
	expect( await groups( page ) ).toEqual( [] );
	await undo();
	await expect( quantity( 'Cab - Black' ) ).toHaveValue( '3' );
	expect( sorted( await rows( page ) ) ).toEqual(
		sorted( [ ...THREE, MAT ] )
	);
	await expectGroup( page, id, 17120 );
} );

// The Cart block offers no undo.
test( 'Cart block: quantity and remove keep a group together', async ( {
	page,
	store,
} ) => {
	const id = await fillCart( page, store, 'block' );
	const quantity = ( name: string ) =>
		page.getByRole( 'spinbutton', {
			name: `Quantity of ${ name } in your cart.`,
		} );
	const remove = ( name: string ) =>
		page
			.getByRole( 'button', { name: `Remove ${ name } from cart` } )
			.click();
	const error = page.locator( '.wc-block-components-notice-banner.is-error' );

	await quantity( 'Cab' ).fill( '3' );
	await expectRows( page, [ ...THREE, MAT ] );
	await expect( quantity( 'Sleeve Blk' ) ).toHaveValue( '3' );
	await expectGroup( page, id, 17120 );

	for ( const part of [ 'Len Long', 'Sleeve Blk', 'Label Set', 'Adapter' ] ) {
		await expect( quantity( part ) ).not.toBeEditable();
	}

	await remove( 'Len Long' );
	await expect( error ).toBeVisible();
	await expectRows( page, [ ...THREE, MAT ] );
	await expectGroup( page, id, 17120 );

	await remove( 'Adapter' );
	await expectRows( page, [ ...THREE_WITHOUT_ADAPTER, MAT ] );
	await expectGroup( page, id, 16100 );

	await remove( 'Cab' );
	await expectRows( page, [ MAT ] );
	expect( await groups( page ) ).toEqual( [] );
	await expect( quantity( 'Demo Mat' ) ).toHaveValue( '1' );
	await expect( quantity( 'Sleeve Blk' ) ).toHaveCount( 0 );
} );
