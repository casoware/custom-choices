import { panel, saved, SCREEN } from './editor-steps';
import {
	button,
	chooseCable,
	chooseFinish,
	fillCheckoutBlock,
	fillClassicCheckout,
	logIn,
	openCable,
} from './shopper';
import { expect, test } from './store';

// C23: 10 percent off the cable of C01, 121.20. That leaves 109.08; with 10 percent tax on each row, 10.91, and 12.00
// for shipping it is 131.99.

test(
	'C23: a coupon in the checkout, a declined payment and one that is taken',
	{ tag: '@Q03' },
	async ( { page, store } ) => {
		await store.addCoupon( {
			code: 'spring',
			discount_type: 'percent',
			amount: '10',
		} );
		await store.useDouble( 'gateway', 'declined_once' );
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

		if ( store.theme === 'classic' ) {
			await page.goto( '/classic-checkout/' );
			await page.locator( '.showcoupon' ).click();
			await page.locator( '#coupon_code' ).fill( 'spring' );
			await page.locator( '[name="apply_coupon"]' ).click();
			await expect( page.locator( '.cart-discount' ) ).toContainText(
				'12.12'
			);
			await fillClassicCheckout( page );
			await expect( page.locator( '.order-total' ) ).toContainText(
				'131.99'
			);
			await page
				.locator( 'label[for="payment_method_cwchoice_test"]' )
				.click();
			await page.locator( '#place_order' ).click();
		} else {
			await page.goto( '/checkout/' );
			await page
				.getByRole( 'button', { name: 'Add coupons' } )
				.first()
				.click();
			await page.getByLabel( 'Enter code' ).first().fill( 'spring' );
			await page
				.getByRole( 'button', { name: 'Apply', exact: true } )
				.first()
				.click();
			await expect(
				page.locator( '.wc-block-components-totals-discount' ).first()
			).toContainText( '12.12' );
			await fillCheckoutBlock( page );
			await expect(
				page
					.locator( '.wc-block-components-totals-footer-item' )
					.first()
			).toContainText( '131.99' );
			await page.getByRole( 'radio', { name: 'Test payment' } ).check();
			await page.getByRole( 'button', { name: 'Place Order' } ).click();
		}

		await expect(
			page.getByText( 'The payment was declined.' ).first()
		).toBeVisible();
		expect( await store.stock( 601 ) ).toBe( 5 );
		await page.getByRole( 'button', { name: 'Place Order' } ).click();
		await expect( page ).toHaveURL( /\/order-received\// );

		expect( await store.orders() ).toMatchObject( [
			{
				payment: 'cwchoice_test',
				lines: [
					{ productId: 100, subtotal: '76.00', total: '68.40' },
					{ productId: 600, subtotal: '18.00', total: '16.20' },
					{ productId: 601, subtotal: '6.00', total: '5.40' },
					{ productId: 602, subtotal: '5.00', total: '4.50' },
					{ productId: 300, subtotal: '16.20', total: '14.58' },
				],
				shipping: '12.00',
				tax: '10.91',
				total: '131.99',
			},
		] );
		expect( await store.log( 'gateway' ) ).toMatchObject( [
			{ event: 'decline', total: '131.99' },
			{ event: 'charge', total: '131.99' },
		] );
		expect( await store.stock( 601 ) ).toBe( 3 );
	}
);

test( 'the editor warns about a coupon and publishes all the same', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await store.addCoupon( {
		code: 'spring',
		discount_type: 'percent',
		amount: '10',
		product_ids: [ 100 ],
	} );
	await logIn( page, 'manager' );
	await page.goto( `${ SCREEN }&definition=cable` );
	await saved( page );

	const text =
		'These coupons lower the price of the main product, but not of the choices: spring.';
	await page.getByText( 'Taxes and coupons to know about' ).click();
	await expect( page.getByText( text ) ).toBeVisible();

	await page
		.getByRole( 'navigation', { name: 'Parts of the definition' } )
		.getByRole( 'button', { name: 'Add an adapter' } )
		.click();
	await panel( page )
		.getByLabel( 'Label', { exact: true } )
		.first()
		.fill( 'Adapters' );
	await saved( page );
	await page.getByRole( 'button', { name: 'Publish…' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog.getByText( text ) ).toBeVisible();
	await dialog
		.getByRole( 'button', { name: 'Publish', exact: true } )
		.click();
	await expect( dialog ).toBeHidden();
	await expect( page.getByText( /^Published · \d+$/ ) ).toBeVisible();
} );
