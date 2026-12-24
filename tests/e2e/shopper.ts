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

/**
 * The cable of C01: 121.20 with the adapter, 109.00 without it.
 *
 * @param page
 */
export async function chooseCable( page: Page ) {
	await page.getByLabel( /length/i ).selectOption( 'long' );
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

	// The block sends the address a moment after the last key, and ignores a click on its button that comes first.
	const sent = page.waitForResponse( ( response ) =>
		( response.request().postData() ?? '' ).includes( '"62701"' )
	);
	await field( 'ZIP Code' ).fill( '62701' );
	await sent;
}
