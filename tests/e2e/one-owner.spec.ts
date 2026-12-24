import type { Browser, Page } from '@playwright/test';
import { overflow } from './carts';
import { dropdown, dropdownsOf } from './imports';
import { button, FORMS, groups, logIn, placeOrder } from './shopper';
import { expect, test, type Store } from './store';

// Another plugin charges for options of a product that has choices: nobody can buy it until one of the two is gone.

const REFUSAL = 'This product is not available at the moment.';

const SIZES = [
	{ width: 1440, height: 900 },
	{ width: 390, height: 844 },
];

/**
 * Somebody saves dropdowns in the other plugin, or removes them.
 *
 * @param browser
 * @param groupsOfOptions
 */
async function save( browser: Browser, groupsOfOptions: object[] ) {
	const context = await browser.newContext( { baseURL: 'http://shop.test' } );
	const staff = await context.newPage();
	await logIn( staff, 'manager' );
	await dropdownsOf( staff, 850, groupsOfOptions );
	await context.close();
}

async function shoot( page: Page, store: Store, name: string ) {
	for ( const size of SIZES ) {
		await page.setViewportSize( size );
		await expect.poll( () => overflow( page ) ).toBe( 0 );
		await page.screenshot( {
			path: `test-results/screens/${ store.theme }-${ name }-${ size.width }.png`,
			fullPage: true,
		} );
	}

	await page.setViewportSize( { width: 1280, height: 800 } );
}

for ( const form of FORMS ) {
	test(
		`a product with the options of two plugins cannot be bought (${ form } form)`,
		{ tag: '@Q13' },
		async ( { page, store, browser } ) => {
			await store.useDouble( 'price_owner' );
			await store.useProductPage( form );
			await store.useCheckout( form );
			await store.publish( 'mat@1' );

			// The page is open when it happens, and the script is there.
			await page.goto( '/product/demo-mat/' );
			await page.waitForLoadState( 'networkidle' );
			await page
				.locator( '#cwchoice-850-mounting' )
				.selectOption( 'loose' );
			await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
				'$13.00'
			);
			await save( browser, [ dropdown() ] );
			await button( page ).click();
			await expect(
				page.getByText( REFUSAL ).filter( { visible: true } ).first()
			).toBeVisible();
			expect( await groups( page ) ).toHaveLength( 0 );
			await shoot( page, store, `two-owners-open-page-${ form }` );

			await page.goto( '/product/demo-mat/' );
			await expect( page.getByText( REFUSAL ) ).toBeVisible();
			await expect( button( page ) ).toHaveCount( 0 );
			await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveCount(
				0
			);
			await shoot( page, store, `two-owners-${ form }` );

			// One is gone.
			await save( browser, [] );
			await page.goto( '/product/demo-mat/' );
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

			// In the cart it waits.
			await save( browser, [ dropdown() ] );
			await page.goto( form === 'classic' ? '/classic-cart/' : '/cart/' );
			await expect(
				page.getByText( REFUSAL ).filter( { visible: true } ).first()
			).toBeVisible();
			await shoot( page, store, `two-owners-cart-${ form }` );
			expect( ( await groups( page ) ).map( ( g ) => g.state ) ).toEqual(
				[ 'blocked' ]
			);

			await save( browser, [] );
			await placeOrder( page, form );
			expect( await store.orders() ).toHaveLength( 1 );
		}
	);
}

test(
	'staff read what to do about the options of two plugins',
	{ tag: '@Q13' },
	async ( { page, store } ) => {
		await store.useDouble( 'price_owner' );
		await store.publish( 'mat@1' );
		await logIn( page, 'manager' );
		await dropdownsOf( page, 850, [ dropdown() ] );
		await page.goto( '/product/demo-mat/' );
		await expect(
			page.getByText( 'Only staff can see this: another plugin charges' )
		).toBeVisible();
		await shoot( page, store, 'two-owners-staff' );

		await page.goto( '/wp-admin/edit.php?post_type=product' );
		const notice = page.locator( '.cwchoice-owned' );
		await expect( notice ).toContainText( 'Demo Mat' );
		await expect(
			page.getByText( 'Has the options of two plugins' )
		).toBeVisible();
		await page.setViewportSize( { width: 1440, height: 900 } );
		await page.screenshot( {
			path: `test-results/screens/${ store.theme }-two-owners-list.png`,
		} );
		await notice.getByRole( 'link', { name: 'Demo Mat' } ).click();
		await expect( page.locator( '.cwchoice-owned' ) ).toBeVisible();
		await page
			.locator( '.cwchoice-owned' )
			.getByRole( 'link', { name: 'Import the dropdowns' } )
			.click();
		await expect( page ).toHaveURL( /custom-choices-import/ );
	}
);
