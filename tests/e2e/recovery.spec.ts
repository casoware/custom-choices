import type { Page, Request, Route } from '@playwright/test';
import { CartPage, CARTS } from './carts';
import {
	button,
	chooseCable,
	chooseFinish,
	groups,
	openCable,
	placeOrder,
} from './shopper';
import { expect, test, type Store } from './store';

/*
 * Gate Q04 through the eyes of a shopper: a group that lost a row, an answer that does not come, a second tab and the
 * back button. What the server does in the middle of a request is in tests/http/InterruptionTest.php.
 */

const total = ( page: Page ) => page.locator( '[data-cwchoice-total]' );
const status = ( page: Page ) => page.locator( '[data-cwchoice-status]' );
const messages = ( page: Page ) => page.locator( '[data-cwchoice-messages]' );

const OPERATIONS = '**/wc/store/v1/cart/extensions*';

/**
 * C01 without the last click: two cables with everything, 121.20.
 *
 * @param page
 * @param store
 */
async function configure( page: Page, store: Store ): Promise< void > {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );
}

async function buyCable( page: Page, store: Store ): Promise< void > {
	await configure( page, store );
	await button( page ).click();
	await expect( status( page ) ).toContainText( 'Added to your cart.' );
}

/**
 * The shop carries out what it is asked, but the answers are lost.
 *
 * @param page
 * @param times How many answers.
 * @return What was asked.
 */
async function loseAnswers( page: Page, times: number ): Promise< Request[] > {
	const asked: Request[] = [];
	await page.route( OPERATIONS, async ( route: Route ) => {
		asked.push( route.request() );

		if ( asked.length > times ) {
			await route.continue();
			return;
		}

		await route.fetch();
		await route.abort();
	} );
	return asked;
}

test.describe( 'an answer that does not come', { tag: '@Q04' }, () => {
	test( 'the page asks again by itself, and the product is in the cart once', async ( {
		page,
		store,
	} ) => {
		await configure( page, store );
		const asked = await loseAnswers( page, 1 );
		await button( page ).click();
		await expect( status( page ) ).toContainText( 'Trying again' );
		await expect( status( page ) ).toContainText( 'Added to your cart.' );

		expect( asked ).toHaveLength( 2 );
		expect( asked[ 1 ]?.postData() ).toBe( asked[ 0 ]?.postData() );
		expect( await groups( page ) ).toMatchObject( [
			{ version: 1, state: 'ok', subtotal: 12120 },
		] );
	} );

	test( 'the shopper hears that it may have worked, and can go on in every way', async ( {
		page,
		store,
	} ) => {
		await configure( page, store );
		const asked = await loseAnswers( page, 3 );
		await button( page ).click();
		await expect( status( page ) ).toContainText(
			'Your change may have reached the cart.'
		);
		await expect(
			status( page ).getByRole( 'link', { name: 'View cart' } )
		).toBeVisible();
		expect( asked ).toHaveLength( 3 );
		await page.screenshot( {
			path: `test-results/screens/${ store.theme }-unsure.png`,
			fullPage: true,
		} );

		// Other choices are another purchase, but not by mistake.
		await page.locator( '#cwchoice-100-label' ).fill( 'OTHER' );
		await expect( total( page ) ).toHaveText( '$121.20' );
		await button( page ).click();
		await expect( status( page ) ).toContainText(
			'Your earlier choices are in your cart already.'
		);
		expect( await groups( page ) ).toHaveLength( 1 );
		await button( page ).click();
		await expect( status( page ) ).toContainText( 'Added to your cart.' );
		expect( await groups( page ) ).toHaveLength( 2 );
	} );

	test( 'the button to try again repeats the same request', async ( {
		page,
		store,
	} ) => {
		await configure( page, store );
		await loseAnswers( page, 3 );
		await button( page ).click();
		await status( page )
			.getByRole( 'button', { name: 'Try again' } )
			.click();
		await expect( status( page ) ).toContainText( 'Added to your cart.' );
		expect( await groups( page ) ).toHaveLength( 1 );
	} );
} );

test(
	'of two tabs the second one is told, and then changes what is there now',
	{ tag: '@Q04' },
	async ( { page, store, context } ) => {
		await buyCable( page, store );
		const [ group ] = await groups( page );
		const address = `/product/cab/?cwchoice_edit=${ group?.id }`;
		const other = await context.newPage();

		for ( const [ tab, label ] of [
			[ page, 'FIRST' ],
			[ other, 'SECOND' ],
		] as const ) {
			await tab.goto( address );
			await tab.locator( '#cwchoice-100-label' ).fill( label );
			await expect( total( tab ) ).toHaveText( '$121.20' );
		}

		await button( page ).click();
		await expect( page ).toHaveURL( /cart\/$/ );
		await button( other ).click();
		await expect( messages( other ) ).toContainText(
			'Your cart was changed in the meantime.'
		);
		await expect( messages( other ) ).toBeFocused();
		await expect(
			status( other ).getByRole( 'link', { name: 'View cart' } )
		).toBeVisible();
		expect( await groups( page ) ).toMatchObject( [ { version: 2 } ] );

		await button( other ).click();
		await expect( other ).toHaveURL( /cart\/$/ );
		expect( await groups( page ) ).toMatchObject( [
			{ id: group?.id, version: 3, state: 'ok' },
		] );

		// Back to the form, which is about the cart as it is now, and changes the same group.
		await other.goBack();
		await expect( other.locator( '#cwchoice-100-label' ) ).toHaveValue(
			'SECOND'
		);
		await expect( total( other ) ).toHaveText( '$121.20' );
		await button( other ).click();
		await expect( other ).toHaveURL( /cart\/$/ );
		expect( await groups( page ) ).toMatchObject( [ { id: group?.id } ] );
	}
);

test(
	'a press before WooCommerce has found the variation is not lost',
	{ tag: '@Q04' },
	async ( { page, store } ) => {
		await buyCable( page, store );
		const [ group ] = await groups( page );
		const quotes: unknown[] = [];
		page.on( 'request', ( request ) => {
			if ( request.url().endsWith( '/quote' ) ) {
				quotes.push( request.postDataJSON().selection.variationId );
			}
		} );
		await page.addInitScript( () =>
			document.addEventListener( 'DOMContentLoaded', () =>
				window.setTimeout( () =>
					document
						.querySelector< HTMLElement >(
							'form.cart button[type="submit"]'
						)
						?.click()
				)
			)
		);
		await page.goto( `/product/cab/?cwchoice_edit=${ group?.id }` );
		await expect( page ).toHaveURL( /cart\/$/ );
		expect( quotes.at( 0 ) ).toBeFalsy();
		expect( quotes.at( -1 ) ).toBe( 101 );
		expect( await groups( page ) ).toMatchObject( [
			{ id: group?.id, state: 'ok', subtotal: 12120 },
		] );
	}
);

test(
	'an early press does not count for choices that the shopper makes after it',
	{ tag: '@Q04' },
	async ( { page, store } ) => {
		await buyCable( page, store );
		const before = await groups( page );
		const asked: string[] = [];
		page.on( 'request', ( request ) => asked.push( request.url() ) );
		await page.addInitScript( () =>
			document.addEventListener( 'DOMContentLoaded', () =>
				window.setTimeout( () => {
					const form = document.querySelector( 'form.cart' );
					form?.querySelector< HTMLElement >(
						'button[type="submit"]'
					)?.click();
					form?.querySelector< HTMLElement >(
						'#cwchoice-100-sleeve'
					)?.click();
				} )
			)
		);
		await page.goto( `/product/cab/?cwchoice_edit=${ before[ 0 ]?.id }` );
		await expect( total( page ) ).not.toHaveText( '$121.20' );
		await expect( status( page ) ).toHaveText( '' );
		await expect( page ).toHaveURL( /cwchoice_edit/ );
		expect(
			asked.filter( ( url ) => url.includes( 'cart/extensions' ) )
		).toEqual( [] );
		expect( await groups( page ) ).toEqual( before );
	}
);

/**
 * A part is gone. The answers are still there, so the shopper only has to confirm them.
 *
 * @param page
 * @param cart
 */
async function completeGroup( page: Page, cart: CartPage ): Promise< void > {
	const host = cart.row( 'Cab' );
	await expect( cart.rows() ).toHaveCount( 5 );
	await expect( cart.error() ).toBeVisible();
	await expect( host ).toContainText( 'Please check:' );
	await expect( cart.remover( host ) ).toBeVisible();
	await host.getByRole( 'link', { name: 'Reconfigure' } ).click();
	await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
		'BENCH'
	);
	await expect( page.locator( '#cwchoice-100-sleeve' ) ).toBeChecked();
}

/**
 * The main product is gone. Its parts are nothing without it, and go together.
 *
 * @param page
 * @param cart
 */
async function removeRest( page: Page, cart: CartPage ): Promise< void > {
	const part = cart.row( 'Len Long' );
	await expect( cart.rows() ).toHaveCount( 5 );
	await expect( cart.error() ).toBeVisible();
	await expect( part ).toContainText( 'Please check:' );
	await expect(
		page.getByRole( 'link', { name: 'Reconfigure' } )
	).toHaveCount( 0 );
	await cart.remover( part ).click();
	await expect( cart.rows() ).toHaveCount( 1 );
	await expect( cart.row( 'Demo Mat' ) ).toBeVisible();
	await expect( cart.error() ).toHaveCount( 0 );
	expect( await groups( page ) ).toEqual( [] );
}

for ( const kind of CARTS ) {
	test.describe( `${ kind } cart`, { tag: '@Q04' }, () => {
		test( 'a group without one of its parts is made complete', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await buyCable( page, store );
			await page.goto( '/?add-to-cart=850' );
			await store.loseRow( 601 );
			await cart.open( store );
			await page.screenshot( {
				path: `test-results/screens/${ store.theme }-${ kind }-incomplete.png`,
				fullPage: true,
			} );
			await completeGroup( page, cart );
			await expect( total( page ) ).toHaveText( '$121.20' );
			await button( page ).click();
			await expect( page ).toHaveURL( /cart\/$/ );
			await expect( cart.rows() ).toHaveCount( 6 );
			await expect( cart.error() ).toHaveCount( 0 );
			await expect( cart.subtotal() ).toHaveText( '$130.20' );
			await placeOrder( page, kind );
			expect( ( await store.orders() )[ 0 ]?.lines ).toHaveLength( 6 );
		} );

		test( 'a group without its main product is removed as a whole', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			await buyCable( page, store );
			await page.goto( '/?add-to-cart=850' );
			await store.loseRow( 101 );
			await cart.open( store );
			await removeRest( page, cart );
		} );

		test( 'a group whose product is not sold now waits for it, or is removed', async ( {
			page,
			store,
		} ) => {
			const cart = new CartPage( page, kind );
			const host = cart.row( 'Cab' );
			const text =
				'This product is not available at the moment. Please remove it from your cart, or try again later.';
			await buyCable( page, store );
			await page.goto( '/?add-to-cart=850' );
			await store.patchCatalog( { 100: { salesMode: 'not_for_sale' } } );
			await cart.open( store );
			await expect( cart.error() ).toContainText( text );
			await expect( host ).toContainText( text );
			await expect(
				page.getByRole( 'link', { name: /Reconfigure|Edit choices/ } )
			).toHaveCount( 0 );

			await store.patchCatalog( { 100: { salesMode: 'retail' } } );
			await cart.open( store );
			await expect(
				host.getByRole( 'link', { name: 'Edit choices' } )
			).toBeVisible();
			await expect( cart.error() ).toHaveCount( 0 );
			expect( await groups( page ) ).toMatchObject( [
				{ version: 1, state: 'ok', subtotal: 12120 },
			] );

			await store.patchCatalog( { 100: { salesMode: 'not_for_sale' } } );
			await cart.open( store );
			await cart.remover( host ).click();
			await expect( cart.rows() ).toHaveCount( 1 );
			await expect( cart.error() ).toHaveCount( 0 );
			await expect( cart.row( 'Demo Mat' ) ).toBeVisible();
		} );
	} );
}

test.describe( 'without JavaScript', { tag: '@Q04' }, () => {
	test.use( { javaScriptEnabled: false } );

	for ( const [ lost, name ] of [
		[ 601, 'a group without one of its parts is made complete' ],
		[ 101, 'a group without its main product is removed as a whole' ],
	] as const ) {
		test( name, async ( { page, store, browser } ) => {
			// The purchase needs no proof here, so it is made with a script.
			const helper = await browser.newContext( {
				baseURL: 'http://shop.test',
				javaScriptEnabled: true,
			} );
			await buyCable( await helper.newPage(), store );
			await page.context().addCookies( await helper.cookies() );
			await helper.close();
			await page.goto( '/?add-to-cart=850' );
			await store.loseRow( lost );
			const cart = new CartPage( page, 'classic' );
			await cart.open( store );

			if ( lost === 101 ) {
				await removeRest( page, cart );
				return;
			}

			await completeGroup( page, cart );
			await button( page ).click();
			await expect( total( page ) ).toHaveText( '$121.20' );
			await expect( messages( page ) ).toContainText(
				'Please check your choices and the price.'
			);
			await button( page ).click();
			await cart.open( store );
			await expect( cart.rows() ).toHaveCount( 6 );
			await expect( cart.subtotal() ).toHaveText( '$130.20' );
			await expect( cart.error() ).toHaveCount( 0 );
		} );
	}
} );
