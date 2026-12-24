import type { Page } from '@playwright/test';
import { expect, test, type Store } from './store';

// A product without any configuration sells as before: 2 adapters at 18.00, 12.00 shipping, 10 percent tax.

async function addTwoAdapters( page: Page ): Promise< void > {
	await page.goto( '/product/adapter/' );
	await page.getByRole( 'spinbutton' ).first().fill( '2' );
	await page
		.getByRole( 'button', { name: 'Add to cart', exact: true } )
		.first()
		.click();
	await expect(
		page.getByText( /added to (your )?cart/i ).first()
	).toBeVisible();
}

async function fillCheckoutBlock( page: Page ): Promise< void > {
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

async function expectOneOrder( page: Page, store: Store ): Promise< void > {
	await expect( page ).toHaveURL( /\/order-received\// );

	const orders = await store.orders();
	expect( orders ).toHaveLength( 1 );
	expect( orders[ 0 ] ).toMatchObject( {
		payment: 'cod',
		lines: [ { productId: 300, quantity: 2, total: '36.00' } ],
		total: '51.60',
	} );
	expect( await store.stock( 300 ) ).toBe( 6 );
}

test(
	'native product through the classic checkout',
	{ tag: '@smoke' },
	async ( { page, store } ) => {
		await store.useCheckout( 'classic' );
		await addTwoAdapters( page );
		await page.goto( '/classic-checkout/' );

		await page.locator( '#billing_first_name' ).fill( 'Alex' );
		await page.locator( '#billing_last_name' ).fill( 'Example' );
		await page.locator( '#billing_address_1' ).fill( '100 Example Street' );
		await page.locator( '#billing_city' ).fill( 'Springfield' );
		await page.locator( '#billing_postcode' ).fill( '62701' );
		await page.locator( '#billing_phone' ).fill( '2175550100' );
		await page.locator( '#billing_email' ).fill( 'alex@shop.test' );
		await expect( page.locator( '.order-total' ) ).toContainText( '51.60' );
		await page.locator( '#place_order' ).click();

		await expectOneOrder( page, store );
	}
);

test(
	'native product through the Checkout block',
	{ tag: '@smoke' },
	async ( { page, store } ) => {
		await store.useCheckout( 'block' );
		await addTwoAdapters( page );
		await page.goto( '/checkout/' );

		await fillCheckoutBlock( page );
		await expect(
			page.locator( '.wc-block-components-totals-footer-item' ).first()
		).toContainText( '51.60' );
		await page.getByRole( 'button', { name: 'Place Order' } ).click();

		await expectOneOrder( page, store );
	}
);

test(
	'gateway double declines once in the Checkout block, then takes one payment',
	{ tag: '@smoke' },
	async ( { page, store } ) => {
		await store.useCheckout( 'block' );
		await store.useDouble( 'gateway', 'declined_once' );
		await addTwoAdapters( page );
		await page.goto( '/checkout/' );
		await fillCheckoutBlock( page );
		await page.getByRole( 'radio', { name: 'Test payment' } ).check();
		const placeOrder = page.getByRole( 'button', { name: 'Place Order' } );
		await placeOrder.click();
		await expect(
			page.getByText( 'The payment was declined.' ).first()
		).toBeVisible();
		await placeOrder.click();
		await expect( page ).toHaveURL( /\/order-received\// );

		const events = ( await store.log( 'gateway' ) ).map( ( e ) => e.event );
		expect( events ).toEqual( [ 'decline', 'charge' ] );
		expect( await store.orders() ).toHaveLength( 1 );
	}
);

test(
	'native product through the Store API',
	{ tag: '@smoke' },
	async ( { request, store } ) => {
		const cart = '/wp-json/wc/store/v1/cart';
		const nonce = ( await request.get( cart ) ).headers().nonce ?? '';
		const headers = { Nonce: nonce };
		const address = {
			first_name: 'Alex',
			last_name: 'Example',
			address_1: '100 Example Street',
			city: 'Springfield',
			state: 'IL',
			postcode: '62701',
			country: 'US',
		};

		await request.post( `${ cart }/add-item`, {
			headers,
			data: { id: 300, quantity: 2 },
		} );
		const placed = await request.post( '/wp-json/wc/store/v1/checkout', {
			headers,
			data: {
				billing_address: { ...address, email: 'alex@shop.test' },
				shipping_address: address,
				payment_method: 'cod',
			},
		} );

		expect( placed.status(), await placed.text() ).toBe( 200 );
		expect( await store.orders() ).toMatchObject( [
			{ payment: 'cod', total: '51.60' },
		] );
		expect( await store.stock( 300 ) ).toBe( 6 );
	}
);
