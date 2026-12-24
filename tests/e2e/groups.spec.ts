import type { Locator, Page } from '@playwright/test';
import { CartPage, CARTS, overflow, type CartKind } from './carts';
import {
	button,
	chooseCable,
	chooseFinish,
	groups,
	openCable,
	placeOrder,
	rows,
} from './shopper';
import { expect, test, type Store } from './store';

/*
 * What a shopper sees of a group, and does with it, in the two cart pages of WooCommerce: C02, C03, V06 and V32 of the
 * vectors, and the states in which a cart cannot be paid for. S02 is in policy.spec.ts.
 */

const total = ( page: Page ) => page.locator( '[data-cwchoice-total]' );
const status = ( page: Page ) => page.locator( '[data-cwchoice-status]' );

const shot = ( page: Page, name: string ) =>
	page.screenshot( {
		path: `test-results/screens/${ process.env.CWCHOICE_THEME }-${ name }.png`,
		fullPage: true,
	} );

/** On an element: how often the script of WooCommerce moved the focus to it. */
const BY_WOOCOMMERCE = 'data-focused-by-woocommerce';

/**
 * From the next page on.
 *
 * @param page
 */
async function countFocusByWooCommerce( page: Page ): Promise< void > {
	await page.addInitScript( ( attribute ) => {
		const focus = HTMLElement.prototype.focus;
		HTMLElement.prototype.focus = function ( options?: FocusOptions ) {
			const script = '/woocommerce/assets/js/frontend/woocommerce.';

			if ( new Error().stack?.includes( script ) ) {
				const times = Number( this.getAttribute( attribute ) );
				this.setAttribute( attribute, String( times + 1 ) );
			}

			focus.call( this, options );
		};
	}, BY_WOOCOMMERCE );
}

/**
 * The classic cart is redrawn at once, but the script of WooCommerce moves the focus to its message again half a
 * second later, from a timer for each of the two events of a removal, wherever the shopper has gone by then: a key
 * pressed right then goes nowhere. Goes on when both timers have run.
 *
 * @param kind
 * @param message Of the removal. The one of an earlier redraw is gone, so its timers do not count.
 */
async function redrawEnded(
	kind: CartKind,
	message: Locator
): Promise< void > {
	if ( kind === 'classic' ) {
		await expect( message ).toHaveAttribute( BY_WOOCOMMERCE, '2' );
	}
}

/**
 * C01: two cables with everything, 121.20.
 *
 * @param page
 * @param store
 */
async function buyCable( page: Page, store: Store ): Promise< void > {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );
	await button( page ).click();
	await expect( status( page ) ).toContainText( 'Added to your cart.' );
}

/**
 * Lamps with the fitted clip.
 *
 * @param page
 * @param quantity
 * @param price
 */
async function buyLamps(
	page: Page,
	quantity: number,
	price: string
): Promise< void > {
	await page.goto( '/product/demo-lamp/' );
	await page.locator( '#pa_mount' ).selectOption( 'desk' );
	await page.locator( '#cwchoice-800-mounting' ).selectOption( 'fitted' );
	await page.getByRole( 'spinbutton' ).first().fill( String( quantity ) );
	await expect( total( page ) ).toHaveText( price );
	await button( page ).click();
	await expect( status( page ) ).toContainText( 'Added to your cart.' );
}

async function expectGroup(
	page: Page,
	kind: CartKind,
	cart: CartPage
): Promise< void > {
	const host = cart.row( 'Cab' );

	for ( const text of [
		/Length:\s*Long/,
		/Sleeve:\s*Yes/,
		/Label text:\s*BENCH/,
		/Total with choices:\s*\$121\.20/,
	] ) {
		await expect( host ).toContainText( text );
	}

	await expect( cart.quantity( host ) ).toBeEditable();
	await expect( cart.remover( host ) ).toBeVisible();

	for ( const [ name, units ] of [
		[ 'Len Long', 2 ],
		[ 'Sleeve Blk', 2 ],
		[ 'Label Set', 1 ],
		[ 'Adapter', 1 ],
	] as const ) {
		const part = cart.row( name );
		await expect( part ).toContainText( /Part of:\s*Cab . Black/ );
		await expect( part ).toHaveClass( /cwchoice-part/ );
		expect( await cart.units( part ) ).toBe( units );
		await expect( cart.remover( part ) ).toHaveCount(
			name === 'Adapter' ? 1 : 0
		);

		if ( kind === 'block' ) {
			await expect( cart.quantity( part ) ).not.toBeEditable();
		} else {
			await expect( cart.quantity( part ) ).toHaveCount( 0 );
		}
	}
}

for ( const kind of CARTS ) {
	test.describe( `${ kind } cart`, () => {
		test( 'the rows of a group belong together and fit a small screen', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await buyCable( page, store );
			await cart.open( store );
			await expectGroup( page, kind, cart );
			expect( await cart.barriers() ).toEqual( [] );
			await shot( page, `${ kind }-cart` );

			await page.setViewportSize( { width: 320, height: 800 } );
			await expect.poll( () => overflow( page ) ).toBe( 0 );
			await shot( page, `${ kind }-cart-320` );

			// The checkout says the same.
			await page.goto(
				kind === 'classic' ? '/classic-checkout/' : '/checkout/'
			);
			const summary = page.locator(
				kind === 'classic'
					? '.woocommerce-checkout-review-order-table'
					: '.wp-block-woocommerce-checkout'
			);
			await expect( summary ).toContainText( /Part of:\s*Cab . Black/ );
			await expect.poll( () => overflow( page ) ).toBe( 0 );
			await shot( page, `${ kind }-checkout-320` );
			await page.setViewportSize( { width: 1280, height: 800 } );
			await expect( summary ).toContainText( /Label text:\s*BENCH/ );
			await shot( page, `${ kind }-checkout` );
		} );

		test(
			'C02: without its last accessory the group loses the discount, and gets both back',
			{ tag: '@Q02' },
			async ( { page, store } ) => {
				const cart = new CartPage( page, kind );
				await countFocusByWooCommerce( page );
				await buyCable( page, store );
				await cart.open( store );

				await cart.remover( cart.row( 'Adapter' ) ).focus();
				await page.keyboard.press( 'Enter' );
				await expect( cart.subtotal() ).toHaveText( '$109.00' );
				expect( await rows( page ) ).toEqual( [
					'8000',
					'1800',
					'600',
					'500',
				] );
				await expect( cart.message( 'Adapter' ) ).toBeVisible();
				await expect( cart.row( 'Cab' ) ).toContainText( '$109.00' );
				await expectFocusIn( page, kind );

				await redrawEnded( kind, cart.message( 'Adapter' ) );
				await cart.undo().focus();
				await page.keyboard.press( 'Enter' );
				await expect( cart.subtotal() ).toHaveText( '$121.20' );
				await expect( cart.row( 'Adapter' ) ).toBeVisible();
				await expectGroup( page, kind, cart );
				await expectSaid( page, kind, cart );
				await expectFocusIn( page, kind );

				await cart.remover( cart.row( 'Adapter' ) ).click();
				await expect( cart.subtotal() ).toHaveText( '$109.00' );
				await placeOrder( page, kind );
				expect( ( await store.orders() )[ 0 ]?.lines ).toMatchObject( [
					{ variationId: 101, quantity: 2, subtotal: '80.00' },
					{ productId: 600, quantity: 2, subtotal: '18.00' },
					{ productId: 601, quantity: 2, subtotal: '6.00' },
					{ productId: 602, quantity: 1, subtotal: '5.00' },
				] );
			}
		);

		test(
			'C03: the quantity of the main product is the quantity of the group',
			{ tag: '@Q02' },
			async ( { page, store } ) => {
				const cart = new CartPage( page, kind );
				await buyCable( page, store );
				await cart.open( store );

				await cart.change( cart.row( 'Cab' ), 3 );
				await expect( cart.subtotal() ).toHaveText( '$171.20' );
				expect( await rows( page ) ).toEqual( [
					'11400',
					'2700',
					'900',
					'500',
					'1620',
				] );

				// The label is set up once, and there is one adapter.
				for ( const [ name, units ] of [
					[ 'Len Long', 3 ],
					[ 'Sleeve Blk', 3 ],
					[ 'Label Set', 1 ],
					[ 'Adapter', 1 ],
				] as const ) {
					await expect
						.poll( () => cart.units( cart.row( name ) ) )
						.toBe( units );
				}

				await placeOrder( page, kind );
				expect( ( await store.orders() )[ 0 ]?.lines ).toMatchObject( [
					{ variationId: 101, quantity: 3, subtotal: '114.00' },
					{ productId: 600, quantity: 3, subtotal: '27.00' },
					{ productId: 601, quantity: 3, subtotal: '9.00' },
					{ productId: 602, quantity: 1, subtotal: '5.00' },
					{ productId: 300, quantity: 1, subtotal: '16.20' },
				] );
			}
		);

		test( 'removing the main product removes the group, and undo brings all of it back', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await countFocusByWooCommerce( page );
			await buyCable( page, store );
			await page.goto( '/?add-to-cart=850' );
			await cart.open( store );

			await cart.remover( cart.row( 'Cab' ) ).focus();
			await page.keyboard.press( 'Enter' );
			await expect( cart.rows() ).toHaveCount( 1 );
			await expect( cart.subtotal() ).toHaveText( '$9.00' );
			await expect( cart.message( 'Cab' ) ).toBeVisible();
			await expectFocusIn( page, kind );

			await redrawEnded( kind, cart.message( 'Cab' ) );
			await cart.undo().focus();
			await page.keyboard.press( 'Enter' );
			await expect( cart.rows() ).toHaveCount( 6 );
			await expect( cart.subtotal() ).toHaveText( '$130.20' );
			await expectGroup( page, kind, cart );
			await expectSaid( page, kind, cart );
			await expectFocusIn( page, kind );

			// The last thing in the cart leaves an empty page with the way back.
			await cart.remover( cart.row( 'Demo Mat' ) ).click();
			await expect( cart.rows() ).toHaveCount( 5 );
			await redrawEnded( kind, cart.message( 'Demo Mat' ) );
			await cart.remover( cart.row( 'Cab' ) ).focus();
			await page.keyboard.press( 'Enter' );
			await expect( cart.rows() ).toHaveCount( 0 );
			await expect( cart.undo() ).toBeVisible();
			await expect(
				kind === 'classic' ? cart.message( 'Cab' ) : cart.undo()
			).toBeFocused();
			await cart.undo().click();
			await expect( cart.rows() ).toHaveCount( 5 );
			expect( await groups( page ) ).toMatchObject( [
				{ state: 'ok', subtotal: 12120 },
			] );
		} );

		test(
			'V06: without the required answer nothing gets into the cart',
			{ tag: '@Q02' },
			async ( { page, store } ) => {
				await store.useCheckout( kind );
				await store.useProductPage( 'classic' );
				await store.publish( 'lamp@1' );
				await page.goto( '/product/demo-lamp/' );
				await page.locator( '#pa_mount' ).selectOption( 'desk' );
				await expect( button( page ) ).not.toHaveClass( /disabled/ );
				await button( page ).click();

				await expect(
					page.locator( '[data-cwchoice-messages]' )
				).toContainText( 'Mounting hardware: Please make a choice.' );
				await expect(
					page.locator( '[data-cwchoice-messages]' )
				).toBeFocused();
				expect( await rows( page ) ).toEqual( [] );

				await page.goto(
					kind === 'classic' ? '/classic-cart/' : '/cart/'
				);
				await expect(
					page.getByText( /cart is (currently )?empty/i ).first()
				).toBeVisible();
			}
		);

		test(
			'V32: an edit of one of two groups leaves the other as it was',
			{ tag: '@Q02' },
			async ( { page, store } ) => {
				const cart = new CartPage( page, kind );
				await store.useProductPage( 'classic' );
				await store.publish( 'lamp@1' );
				await buyLamps( page, 2, '$80.00' );
				await buyLamps( page, 1, '$40.00' );
				const [ first, second ] = await groups( page );
				await cart.open( store );
				await expect( cart.row( 'Demo Lamp' ) ).toHaveCount( 2 );

				await cart
					.row( 'Demo Lamp' )
					.first()
					.getByRole( 'link', { name: 'Edit choices' } )
					.click();
				await expect(
					page.locator( '#cwchoice-800-mounting' )
				).toHaveValue( 'fitted' );
				await expect( button( page ) ).toHaveText( 'Update cart' );
				await page
					.locator( '#cwchoice-800-mounting' )
					.selectOption( 'none' );
				await expect( total( page ) ).toHaveText( '$60.00' );
				await button( page ).click();
				await expect( page ).toHaveURL( /cart\/$/ );

				await expect( cart.subtotal() ).toHaveText( '$100.00' );
				expect( await groups( page ) ).toMatchObject( [
					{
						id: first?.id,
						version: ( first?.version ?? 0 ) + 1,
						subtotal: 6000,
					},
					{
						id: second?.id,
						version: second?.version,
						subtotal: 4000,
					},
				] );
				await expect( cart.row( 'Demo Lamp' ).first() ).toContainText(
					/Mounting hardware:\s*None/
				);
				await expect( cart.row( 'Demo Lamp' ).last() ).toContainText(
					/Mounting hardware:\s*Fitted clip/
				);

				const [ lamps, clips ] = [
					await store.stock( 801 ),
					await store.stock( 810 ),
				];
				await placeOrder( page, kind );
				expect( await store.stock( 801 ) ).toBe( ( lamps ?? 0 ) - 3 );
				expect( await store.stock( 810 ) ).toBe( ( clips ?? 0 ) - 1 );
			}
		);

		test( 'a price that went up waits for the shopper', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await buyCable( page, store );
			await store.patchCatalog( { 600: { active: 1000 } } );
			await cart.open( store );
			const host = cart.row( 'Cab' );

			await expect( cart.error() ).toContainText(
				/Cab . Black.*have changed/
			);
			await expect( host ).toContainText( /Please check:.*have changed/ );
			await expect( host ).toContainText( /New total:\s*\$123\.20/ );
			await expect( cart.subtotal() ).toHaveText( '$121.20' );
			await expect(
				host.getByRole( 'link', { name: 'Reconfigure' } )
			).toHaveAttribute( 'href', /cwchoice_edit=/ );
			await expect( cart.remover( host ) ).toBeVisible();
			expect( await cart.barriers() ).toEqual( [] );
			await shot( page, `${ kind }-changed` );
			await page.setViewportSize( { width: 320, height: 800 } );
			await expect.poll( () => overflow( page ) ).toBe( 0 );
			await shot( page, `${ kind }-changed-320` );

			await host
				.getByRole( 'link', { name: 'Accept new price' } )
				.focus();
			await page.keyboard.press( 'Enter' );
			await expect( cart.subtotal() ).toHaveText( '$123.20' );
			await expect( cart.error() ).toHaveCount( 0 );
			await expect(
				host.getByRole( 'link', { name: 'Edit choices' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'link', { name: 'Accept new price' } )
			).toHaveCount( 0 );
			await expectFocusIn( page, kind );
			expect( await groups( page ) ).toMatchObject( [
				{ state: 'ok', subtotal: 12320 },
			] );
			await placeOrder( page, kind );
		} );

		test( 'a group that cannot be bought says why and can be changed', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await buyCable( page, store );
			await store.patchCatalog( { 601: { stock: 0 } } );
			await cart.open( store );
			const host = cart.row( 'Cab' );

			await expect( cart.error() ).toContainText( 'stock' );
			await expect( host ).toContainText( /Please check:.*stock/ );
			await expect(
				page.getByRole( 'link', { name: 'Accept new price' } )
			).toHaveCount( 0 );

			await host.getByRole( 'link', { name: 'Reconfigure' } ).click();
			await page.locator( '#cwchoice-100-sleeve' ).uncheck();
			await expect( total( page ) ).toHaveText( '$115.20' );
			await button( page ).click();
			await expect( page ).toHaveURL( /cart\/$/ );
			await expect( cart.subtotal() ).toHaveText( '$115.20' );
			await expect( cart.error() ).toHaveCount( 0 );
			await expect( cart.row( 'Sleeve Blk' ) ).toHaveCount( 0 );
		} );
	} );
}

/**
 * The shopper who used the keyboard goes on where the change was: in the cart or at the message about it.
 *
 * @param page
 * @param kind
 */
async function expectFocusIn( page: Page, kind: CartKind ): Promise< void > {
	await expect(
		page.locator(
			kind === 'classic'
				? '.woocommerce :focus'
				: '.wp-block-woocommerce-cart :focus'
		)
	).toBeVisible();
}

/**
 * The return of something is written on the classic page and read out by the block, where it can be seen.
 *
 * @param page
 * @param kind
 * @param cart
 */
async function expectSaid(
	page: Page,
	kind: CartKind,
	cart: CartPage
): Promise< void > {
	const text = 'It is back in your cart.';

	if ( kind === 'classic' ) {
		await expect( cart.message( text ) ).toBeVisible();
	} else {
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
			text
		);
	}
}

test( 'the checkout block accepts a new price without leaving the page', async ( {
	page,
	store,
} ) => {
	await buyCable( page, store );
	await store.patchCatalog( { 600: { active: 1000 } } );
	await store.useCheckout( 'block' );
	await page.goto( '/checkout/' );
	const summary = page.locator( '.wc-block-components-order-summary' );
	await summary.getByRole( 'link', { name: 'Accept new price' } ).click();
	await expect(
		summary.getByRole( 'link', { name: 'Edit choices' } )
	).toBeFocused();
	await expect( page ).toHaveURL( /\/checkout\/$/ );
	await expect(
		page.locator( '.wc-block-components-notice-banner.is-error' )
	).toHaveCount( 0 );
	expect( await groups( page ) ).toMatchObject( [
		{ state: 'ok', subtotal: 12320 },
	] );
} );

test.describe( 'without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the classic cart accepts a price, removes a group and brings it back', async ( {
		page,
		store,
		browser,
	} ) => {
		// The purchase needs no proof here, so it is made with a script.
		const helper = await browser.newContext( {
			baseURL: 'http://shop.test',
			javaScriptEnabled: true,
		} );
		await buyCable( await helper.newPage(), store );
		await page.context().addCookies( await helper.cookies() );
		await helper.close();
		await store.patchCatalog( { 600: { active: 1000 } } );
		const cart = new CartPage( page, 'classic' );
		await cart.open( store );

		await page.getByRole( 'link', { name: 'Accept new price' } ).click();
		await expect( cart.message( 'Your cart was updated.' ) ).toBeVisible();
		await expect( cart.subtotal() ).toHaveText( '$123.20' );

		await cart.remover( cart.row( 'Cab' ) ).click();
		await expect( cart.rows() ).toHaveCount( 0 );
		await cart.undo().click();
		await expect( cart.rows() ).toHaveCount( 5 );
		await expect( cart.subtotal() ).toHaveText( '$123.20' );
	} );
} );
