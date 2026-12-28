import type { Page } from '@playwright/test';
import { expect, type Store } from './store';

// Steps that several flows share.

/** The two add forms of WooCommerce. The block needs a block theme. */
export const FORMS =
	process.env.CWCHOICE_THEME === 'block'
		? ( [ 'classic', 'block' ] as const )
		: ( [ 'classic' ] as const );

export type FormKind = ( typeof FORMS )[ number ];

export const button = ( page: Page ) =>
	page
		.locator(
			'form.cart button[type="submit"], form button.wp-block-button__link'
		)
		.first();

export async function openCable( page: Page, store: Store, form: FormKind ) {
	await store.useProductPage( form );
	await store.publish( 'cable@7' );
	await page.goto( '/product/cab/' );
}

export async function chooseFinish(
	page: Page,
	form: FormKind,
	finish: string
) {
	if ( form === 'classic' ) {
		await page.locator( '#pa_finish' ).selectOption( finish );
		// The script of WooCommerce answers a moment later.
		await expect( button( page ) ).not.toHaveClass( /disabled/ );
	} else {
		await page
			.getByText( new RegExp( `^${ finish }$`, 'i' ) )
			.first()
			.click();
	}
}

export interface Group {
	id: string;
	version: number;
	state: string;
	subtotal: number;
}

/**
 * The configured products in the cart of this shopper.
 *
 * @param page
 */
export async function groups( page: Page ): Promise< Group[] > {
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	return ( await cart.json() ).extensions[ 'casoware-custom-choices' ].groups;
}

/**
 * The amount of every row in the cart of this shopper. The row of a choice has none: the main product has its price.
 *
 * @param page
 */
export async function rows( page: Page ): Promise< string[] > {
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	return ( await cart.json() ).items.map(
		( item: { totals: { line_subtotal: string } } ) =>
			item.totals.line_subtotal
	);
}

/**
 * The cable of C01: 121.20 with the adapter, 109.00 without it.
 *
 * @param page
 */
export async function chooseCable( page: Page ) {
	// The mini-cart can have buttons with the same word.
	await page
		.locator( '[data-cwchoice-configurator]' )
		.getByLabel( /length/i )
		.selectOption( 'long' );
	await page.locator( '#cwchoice-100-sleeve' ).check();
	await page.locator( '#cwchoice-100-label' ).fill( 'BENCH' );
	await page
		.locator( '[data-cwchoice-control="offer"] input[type="checkbox"]' )
		.first()
		.check();
	await page.getByRole( 'spinbutton' ).last().fill( '2' );
}

export async function fillClassicCheckout( page: Page ): Promise< void > {
	await page.locator( '#billing_first_name' ).fill( 'Alex' );
	await page.locator( '#billing_last_name' ).fill( 'Example' );
	await page.locator( '#billing_address_1' ).fill( '100 Example Street' );
	await page.locator( '#billing_city' ).fill( 'Springfield' );
	await page.locator( '#billing_postcode' ).fill( '62701' );
	await page.locator( '#billing_phone' ).fill( '2175550100' );
	await page.locator( '#billing_email' ).fill( 'alex@shop.test' );
}

export async function fillCheckoutBlock( page: Page ): Promise< void > {
	const field = ( name: string ) => page.getByLabel( name ).first();
	await field( 'Email address' ).fill( 'alex@shop.test' );
	await field( 'First name' ).fill( 'Alex' );
	await field( 'Last name' ).fill( 'Example' );
	await page
		.getByLabel( 'Address', { exact: true } )
		.fill( '100 Example Street' );
	await field( 'City' ).fill( 'Springfield' );
	await field( 'Phone' ).fill( '2175550100' );

	// The block sends the address a moment after the last key, and ignores a click on its button that comes first.
	const sent = page.waitForResponse( ( response ) =>
		( response.request().postData() ?? '' ).includes( '"62701"' )
	);
	await field( 'ZIP Code' ).fill( '62701' );
	await sent;
}

/**
 * The users of a test store have their name as password.
 *
 * @param page
 * @param login Such as `customer` or `manager`.
 */
export async function logIn( page: Page, login: string ): Promise< void > {
	await page.goto( '/wp-login.php' );
	// The page moves the focus to the name a moment after it loaded. A password that is typed then lands there.
	await expect( page.locator( '#user_login' ) ).toBeFocused();
	await page.locator( '#user_login' ).fill( login );
	await page.locator( '#user_pass' ).fill( login );
	await page.locator( '#wp-submit' ).click();
	await page.waitForURL( /(my-account|wp-admin)/ );
}

/**
 * Fill the checkout with the address of the tests, place the order and wait for its confirmation.
 *
 * @param page
 * @param checkout The shortcode page or the block page.
 */
export async function placeOrder(
	page: Page,
	checkout: 'classic' | 'block'
): Promise< void > {
	if ( checkout === 'classic' ) {
		await page.goto( '/classic-checkout/' );
		await fillClassicCheckout( page );
		await page.locator( '#place_order' ).click();
	} else {
		await page.goto( '/checkout/' );
		await fillCheckoutBlock( page );
		await page.getByRole( 'button', { name: 'Place Order' } ).click();
	}

	await expect( page ).toHaveURL( /\/order-received\// );
}
