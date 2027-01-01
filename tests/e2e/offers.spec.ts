import type { Page } from '@playwright/test';
import {
	button,
	chooseCable,
	chooseFinish,
	FORMS,
	groups,
	openCable,
	rows,
	type FormKind,
} from './shopper';
import { expect, test, type Store } from './store';

// An accessory that the shopper can tie to the cable, with a discount, or buy as an item of its own.

const OWN = 'Add as an item of its own';

/**
 * Two cables with the adapter, ready to buy.
 *
 * @param page
 * @param store
 * @param form
 */
async function chooseBoth(
	page: Page,
	store: Store,
	form: FormKind
): Promise< void > {
	await openCable( page, store, form );
	await store.revise( 'cable@7', { offer: { link: 'shopper' } } );
	await page.goto( '/product/cab/' );
	await chooseCable( page );
	await chooseFinish( page, form, 'black' );
}

async function buy( page: Page, amount: string ): Promise< void > {
	await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
		amount
	);
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
}

for ( const form of FORMS ) {
	test(
		`the shopper sees what each way costs and means (${ form } form)`,
		{ tag: '@Q05a' },
		async ( { page, store } ) => {
			await chooseBoth( page, store, form );
			const offer = page.locator( '[data-cwchoice-control="offer"]' );
			const total = page.locator( '[data-cwchoice-total]' );

			const notes = page.locator( '[data-cwchoice-notes]' );

			await expect( total ).toHaveText( '$121.20' );
			await expect( notes ).toHaveText(
				'You save $4.00 because of your choices.'
			);
			await expect( page.getByText( 'Subtotal for 2' ) ).toBeVisible();
			await expect(
				offer.getByText( 'instead of $18.00' )
			).toBeVisible();
			await expect( offer.getByLabel( OWN ) ).toHaveAccessibleDescription(
				'At the usual price of $18.00 each. It stays in the cart when you remove the main product.'
			);

			await offer.getByLabel( OWN ).check();
			await expect( total ).toHaveText( '$127.00' );
			await expect( notes ).toHaveText(
				'Adapter: Added to the cart as an item of its own.'
			);
			await expect( offer.getByLabel( OWN ) ).toBeChecked();

			await offer.getByLabel( OWN ).uncheck();
			await expect( total ).toHaveText( '$121.20' );
		}
	);
}

for ( const cart of [ 'classic', 'block' ] as const ) {
	test(
		`removing the host keeps an item of its own (${ cart } cart)`,
		{ tag: '@Q05a' },
		async ( { page, store } ) => {
			await chooseBoth( page, store, 'classic' );
			await buy( page, '$121.20' );
			await page.reload();
			await chooseCable( page );
			await chooseFinish( page, 'classic', 'black' );
			await page.getByLabel( OWN ).check();
			await buy( page, '$127.00' );
			expect( await groups( page ) ).toHaveLength( 2 );

			await page.goto( cart === 'classic' ? '/classic-cart/' : '/cart/' );
			const line = page
				.locator(
					cart === 'classic'
						? 'tr.cart_item'
						: '.wc-block-cart-items__row'
				)
				.filter( { has: page.locator( 'a[href*="/product/cab/"]' ) } );

			for ( const left of [ 1, 0 ] ) {
				await line
					.first()
					.locator(
						cart === 'classic'
							? 'a.remove'
							: '.wc-block-cart-item__remove-link'
					)
					.click();
				await expect( line ).toHaveCount( left );
			}

			await expect
				.poll( async () => ( await groups( page ) ).length )
				.toBe( 0 );
			expect( await rows( page ) ).toEqual( [ '1800' ] );
			await expect( page.getByText( 'Adapter' ).first() ).toBeVisible();
		}
	);
}
