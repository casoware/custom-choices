import type { Page } from '@playwright/test';
import { CartPage, CARTS } from './carts';
import {
	button,
	chooseCable,
	chooseFinish,
	groups,
	openCable,
} from './shopper';
import { expect, test } from './store';

// The Mini-Cart block, the cart widget of the classic theme and the cart page tell the same about the same cart.

const PART = 'Adapter';
const CHOICE = 'Sleeve';

/**
 * Open the Mini-Cart block.
 *
 * @param page
 */
async function openDrawer( page: Page ) {
	await page.goto( '/small-cart/' );
	await page
		.locator( 'main, #content' )
		.locator( '.wc-block-mini-cart__button' )
		.first()
		.click();
	const drawer = page.locator( '.wc-block-mini-cart__drawer' );
	await expect(
		drawer.locator( '.wc-block-cart-items__row' ).first()
	).toBeVisible();
	return drawer;
}

test( 'small carts show the count, the amount and the rows of the cart page', async ( {
	page,
	store,
} ) => {
	await store.addPage( 'small-cart', '<!-- wp:woocommerce/mini-cart /-->' );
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

	// Lower prices are taken over without a question, everywhere at once: 121.20 less 2 x 1.00.
	await store.patchCatalog( { 600: { active: 800 } } );

	for ( const kind of CARTS ) {
		const cart = new CartPage( page, kind );
		await cart.open( store );
		await expect( cart.subtotal() ).toHaveText( '$119.20' );
		const units = await Promise.all(
			( await cart.rows().all() ).map( ( row ) => cart.units( row ) )
		);
		expect( units.reduce( ( sum, count ) => sum + count ) ).toBe( 3 );
	}

	const drawer = await openDrawer( page );
	await expect(
		page.locator( '.wc-block-mini-cart__badge' ).first()
	).toHaveText( '3' );
	await expect(
		drawer.locator( '.wc-block-mini-cart__footer-subtotal' )
	).toContainText( '$119.20' );
	const row = ( name: string ) =>
		drawer.locator( '.wc-block-cart-items__row' ).filter( {
			has: page
				.locator( '.wc-block-components-product-name' )
				.filter( { hasText: name } ),
		} );
	const remover = ( name: string ) =>
		row( name ).locator( '.wc-block-cart-item__remove-link' );
	await expect( row( PART ) ).toContainText( /Part of:\s*Cab . Black/ );
	await expect( remover( PART ) ).toBeVisible();
	await expect( row( CHOICE ) ).toBeHidden();
	await expect(
		row( 'Cab' ).first().getByRole( 'link', { name: 'Edit choices' } )
	).toBeVisible();
	await page.screenshot( {
		path: `test-results/screens/${ process.env.CWCHOICE_THEME }-mini-cart.png`,
	} );

	if ( store.theme === 'classic' ) {
		// Storefront shows the widget in its header.
		await page.goto( '/shop/' );
		await expect( page.locator( '.site-header-cart .count' ) ).toHaveText(
			'3 items'
		);
		await page.locator( '.site-header-cart' ).hover();
		const widget = page.locator( '.widget_shopping_cart' ).first();
		await expect( widget.locator( '.total' ) ).toContainText( '$119.20' );
		await expect( widget.locator( '.cwchoice-part' ) ).toHaveCount( 1 );
		await expect( widget.locator( 'a.remove' ) ).toHaveCount( 2 );
		await page.screenshot( {
			path: 'test-results/screens/classic-widget.png',
		} );
	}
} );

test( 'the Mini-Cart block removes a group as one', async ( {
	page,
	store,
} ) => {
	await store.addPage( 'small-cart', '<!-- wp:woocommerce/mini-cart /-->' );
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

	const drawer = await openDrawer( page );
	await drawer.locator( '.wc-block-cart-item__remove-link' ).first().click();
	await expect( drawer.locator( '.wc-block-cart-items__row' ) ).toHaveCount(
		0
	);
	await expect.poll( async () => ( await groups( page ) ).length ).toBe( 0 );
} );
