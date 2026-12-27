import {
	button,
	chooseCable,
	chooseFinish,
	FORMS,
	groups,
	logIn,
	openCable,
	placeOrder,
	rows,
} from './shopper';
import { expect, test } from './store';

// A product that is sold only as a component: nobody finds it, and everybody can choose it at its host.

for ( const cart of [ 'classic', 'block' ] as const ) {
	test(
		`S02: the sleeve cannot be found, and sells through its host (${ cart } cart)`,
		{ tag: '@Q05a' },
		async ( { page, store } ) => {
			await store.useCheckout( cart );
			await openCable( page, store, 'classic' );
			await page.goto( '/?s=sleeve&post_type=product' );
			await expect( page.getByText( 'Sleeve Blk' ) ).toHaveCount( 0 );
			expect(
				( await page.goto( '/product/sleeve-blk/' ) )?.status()
			).toBe( 404 );
			await expect( page.getByText( 'Sleeve Blk' ) ).toHaveCount( 0 );

			await page.goto( '/product/cab/' );
			await chooseCable( page );
			await chooseFinish( page, 'classic', 'black' );
			await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
				'$121.20'
			);
			await button( page ).click();
			await expect(
				page.locator( '[data-cwchoice-status]' )
			).toContainText( 'Added to your cart.' );
			expect( await rows( page ) ).toEqual( [
				'10500',
				'0',
				'0',
				'0',
				'1620',
			] );

			// The cart and the order name the answer, and not a product that does not exist for the shopper.
			await page.goto( cart === 'classic' ? '/classic-cart/' : '/cart/' );
			await expect(
				page
					.getByText( /Sleeve:/ )
					.filter( { visible: true } )
					.first()
			).toBeVisible();
			await expect( page.getByText( 'Sleeve Blk' ) ).toHaveCount( 0 );

			await placeOrder( page, cart );
			await expect(
				page
					.getByText( /Sleeve:/ )
					.filter( { visible: true } )
					.first()
			).toBeVisible();
			await expect( page.getByText( 'Sleeve Blk' ) ).toHaveCount( 0 );
			expect( await store.stock( 601 ) ).toBe( 3 );
		}
	);
}

for ( const form of FORMS ) {
	test(
		`staff see the page of a component without a way to buy it (${ form } form)`,
		{ tag: '@Q05a' },
		async ( { page, store } ) => {
			await store.useProductPage( form );
			await logIn( page, 'manager' );
			expect(
				( await page.goto( '/product/sleeve-blk/' ) )?.status()
			).toBe( 200 );
			await expect(
				page.getByText( 'This product is not sold on its own.' )
			).toBeVisible();
			await expect( button( page ) ).toHaveCount( 0 );
		}
	);

	test(
		`a list leads to the choices that a product needs (${ form } form)`,
		{ tag: '@Q05a' },
		async ( { page, store } ) => {
			await store.useProductPage( form );
			await store.publish( 'mat@1' );
			await store.revise( 'mat@1', { mounting: { required: true } } );
			await page.goto( '/shop/' );
			await page
				.getByRole( 'link', { name: /Configure .Demo Mat/ } )
				.first()
				.click();
			await expect( page ).toHaveURL( /\/product\/demo-mat\// );
			await page.waitForLoadState( 'networkidle' );

			await page
				.locator( '#cwchoice-850-mounting' )
				.selectOption( 'loose' );
			await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
				'$13.00'
			);
			await button( page ).click();
			await expect(
				page.locator( '[data-cwchoice-status]' )
			).toContainText( 'Added to your cart.' );
			expect( await groups( page ) ).toHaveLength( 1 );
		}
	);
}
