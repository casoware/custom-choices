import type { Page } from '@playwright/test';
import { expect, test, type Store } from './store';

/** The two add forms of WooCommerce. The block needs a block theme. */
const FORMS =
	process.env.CWCHOICE_THEME === 'block'
		? ( [ 'classic', 'block' ] as const )
		: ( [ 'classic' ] as const );

type FormKind = ( typeof FORMS )[ number ];

interface Group {
	id: string;
	version: number;
	state: string;
	subtotal: number;
}

const total = ( page: Page ) => page.locator( '[data-cwchoice-total]' );
const errors = ( page: Page ) =>
	page.locator( '[data-cwchoice-messages] .cwchoice-errors' );
const button = ( page: Page ) =>
	page
		.locator(
			'form.cart button[type="submit"], form button.wp-block-button__link'
		)
		.first();

async function openCable( page: Page, store: Store, form: FormKind ) {
	await store.useProductPage( form );
	await store.publish( 'cable@7' );
	await page.goto( '/product/cab/' );
}

async function chooseFinish( page: Page, form: FormKind, finish: string ) {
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
async function chooseCable( page: Page ) {
	await page.getByLabel( /length/i ).selectOption( 'long' );
	await page.locator( '#cwchoice-100-sleeve' ).check();
	await page.locator( '#cwchoice-100-label' ).fill( 'BENCH' );
	await page
		.locator( '[data-cwchoice-control="offer"] input[type="checkbox"]' )
		.first()
		.check();
	await page.getByRole( 'spinbutton' ).last().fill( '2' );
}

async function groups( page: Page ): Promise< Group[] > {
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	return ( await cart.json() ).extensions[ 'casoware-custom-choices' ].groups;
}

async function rows( page: Page ): Promise< string[] > {
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	return ( await cart.json() ).items.map(
		( item: { totals: { line_subtotal: string } } ) =>
			item.totals.line_subtotal
	);
}

for ( const form of FORMS ) {
	test(
		`the ${ form } form follows every change and sells what it shows`,
		{ tag: '@smoke' },
		async ( { page, store } ) => {
			await openCable( page, store, form );
			await chooseCable( page );
			await chooseFinish( page, form, 'black' );
			await expect( total( page ) ).toHaveText( '$121.20' );

			// Another variation has another price.
			await chooseFinish( page, form, 'blue' );
			await expect( total( page ) ).not.toHaveText( '$121.20' );
			await chooseFinish( page, form, 'black' );
			await expect( total( page ) ).toHaveText( '$121.20' );

			// C02: without the adapter the discount is gone.
			await page
				.locator(
					'[data-cwchoice-control="offer"] input[type="checkbox"]'
				)
				.first()
				.uncheck();
			await expect( total( page ) ).toHaveText( '$109.00' );

			await page.evaluate( () => {
				document.body.addEventListener(
					'wc-blocks_added_to_cart',
					() => {
						document.body.dataset.told = String(
							Number( document.body.dataset.told ?? 0 ) + 1
						);
					}
				);
			} );
			await button( page ).click();
			await expect(
				page.locator( '[data-cwchoice-status]' )
			).toContainText( 'Added to your cart.' );
			await expect( page.locator( 'body' ) ).toHaveAttribute(
				'data-told',
				'1'
			);
			expect( await rows( page ) ).toEqual( [
				'8000',
				'1800',
				'600',
				'500',
			] );
		}
	);

	test( `C05: an edit in the ${ form } form keeps what it does not touch`, async ( {
		page,
		store,
	} ) => {
		await openCable( page, store, form );
		await chooseCable( page );
		await chooseFinish( page, form, 'black' );
		await expect( total( page ) ).toHaveText( '$121.20' );
		await button( page ).click();
		await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
			'Added'
		);

		const [ group ] = await groups( page );
		await page.goto( `/product/cab/?cwchoice_edit=${ group?.id }` );
		await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
			'BENCH'
		);
		// The block replaces its text when it has the cart.
		await page.waitForLoadState( 'networkidle' );
		await expect( button( page ) ).toHaveText( /update cart/i );
		await expect( button( page ) ).toHaveAccessibleName( /update cart/i );
		await page.locator( '#cwchoice-100-sleeve' ).uncheck();
		await expect( total( page ) ).toHaveText( '$115.20' );
		await button( page ).click();
		await expect( page ).toHaveURL( /\/(classic-)?cart\// );

		expect( await rows( page ) ).toEqual( [
			'7600',
			'1800',
			'500',
			'1620',
		] );
		expect( await groups( page ) ).toMatchObject( [
			{ id: group?.id, version: 2, state: 'ok', subtotal: 11520 },
		] );
	} );

	test( `C06: the ${ form } form names a missing answer and keeps the others`, async ( {
		page,
		store,
	} ) => {
		await openCable( page, store, form );
		await chooseCable( page );
		await page.getByLabel( /length/i ).selectOption( '' );
		await chooseFinish( page, form, 'black' );
		await button( page ).click();

		await expect( errors( page ) ).toBeVisible();
		await expect(
			page.locator( '[data-cwchoice-messages]' )
		).toBeFocused();
		await expect( page.locator( '#cwchoice-100-length' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
			'BENCH'
		);
		expect( await rows( page ) ).toEqual( [] );

		await errors( page ).getByRole( 'link' ).first().click();
		await page.getByLabel( /length/i ).selectOption( 'long' );
		await expect( errors( page ) ).toHaveCount( 0 );
		await expect( total( page ) ).toHaveText( '$121.20' );
	} );
}

test( 'a lost connection loses no input, and a repeated purchase buys once', async ( {
	page,
	store,
} ) => {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );

	// The operation arrives, its answer does not.
	const bodies: string[] = [];
	await page.route( '**/cart/extensions*', async ( route ) => {
		bodies.push( route.request().postData() ?? '' );
		await route.fetch();
		await route.abort();
	} );
	await button( page ).click();
	const status = page.locator( '[data-cwchoice-status]' );
	await expect( status ).toContainText( 'Your choices are still here.' );
	await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
		'BENCH'
	);

	await page.unroute( '**/cart/extensions*' );
	await page.route( '**/cart/extensions*', async ( route ) => {
		bodies.push( route.request().postData() ?? '' );
		await route.continue();
	} );
	await status.getByRole( 'button', { name: 'Try again' } ).click();
	await expect( status ).toContainText( 'Added to your cart.' );
	expect( bodies ).toHaveLength( 2 );
	expect( bodies[ 1 ] ).toBe( bodies[ 0 ] );
	expect( await groups( page ) ).toHaveLength( 1 );
} );

test( 'a price that changed is shown before anything is bought', async ( {
	page,
	store,
} ) => {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );
	await store.patchCatalog( { 300: { active: 2000 } } );
	await button( page ).click();

	await expect( total( page ) ).toHaveText( '$123.00' );
	await expect( errors( page ) ).toBeVisible();
	expect( await groups( page ) ).toEqual( [] );

	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
	expect( await groups( page ) ).toMatchObject( [ { subtotal: 12300 } ] );
} );

test( 'choices that the merchant changed meanwhile appear in the open page', async ( {
	page,
	store,
} ) => {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );
	await store.relabel( 'cable@7', { length: 'Cable length' } );

	await button( page ).click();
	await expect( errors( page ) ).toBeVisible();
	await expect( page.getByLabel( 'Cable length' ) ).toHaveValue( 'long' );
	await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
		'BENCH'
	);
	await expect( total( page ) ).toHaveText( '$121.20' );

	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
} );

test( 'an answer to older choices is ignored', async ( { page, store } ) => {
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '$121.20' );

	let isFirst = true;
	await page.route( '**/v1/quote*', async ( route ) => {
		if ( isFirst ) {
			isFirst = false;
			await new Promise( ( done ) => setTimeout( done, 2000 ) );
		}
		await route.continue().catch( () => undefined );
	} );
	const late = page.waitForRequest( '**/v1/quote*' );
	await page.locator( '#cwchoice-100-sleeve' ).uncheck();
	await late;
	await page.locator( '#cwchoice-100-sleeve' ).check();
	await page
		.locator( '[data-cwchoice-control="offer"] input[type="checkbox"]' )
		.first()
		.uncheck();
	await expect( total( page ) ).toHaveText( '$109.00' );
	await page.waitForTimeout( 2500 );
	await expect( total( page ) ).toHaveText( '$109.00' );
} );

test.describe( 'without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test(
		'C01: the price is shown first and bought second',
		{ tag: '@smoke' },
		async ( { page, store } ) => {
			await openCable( page, store, 'classic' );
			await chooseCable( page );
			await page.locator( '#pa_finish' ).selectOption( 'black' );
			await button( page ).click();

			await expect( total( page ) ).toHaveText( '$121.20' );
			expect( await rows( page ) ).toEqual( [] );

			await button( page ).click();
			await expect(
				page.getByText( /added to your cart/i ).first()
			).toBeVisible();
			expect( await rows( page ) ).toEqual( [
				'7600',
				'1800',
				'600',
				'500',
				'1620',
			] );
		}
	);
} );
