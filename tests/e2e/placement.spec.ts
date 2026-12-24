import type { Page } from '@playwright/test';
import { overflow } from './carts';
import { button, chooseCable, chooseFinish, groups, rows } from './shopper';
import { expect, test } from './store';

// The form of a product in a page of the merchant, as a block and as a shortcode.

const BLOCK =
	'<!-- wp:casoware-custom-choices/configurator {"productId":800} /-->';
const SHORTCODE =
	'<!-- wp:shortcode -->[cwchoice_configurator product="100"]<!-- /wp:shortcode -->';

const configurator = ( page: Page, product: number ) =>
	page
		.locator( 'form.cart' )
		.filter( { has: page.locator( `#cwchoice-${ product }-form` ) } );

const add = ( page: Page, product: number ) =>
	configurator( page, product )
		.locator( 'button[type="submit"]' )
		.first()
		.click();

const total = ( page: Page, product: number ) =>
	configurator( page, product ).locator( '[data-cwchoice-total]' );

const status = ( page: Page, product: number ) =>
	configurator( page, product ).locator( '[data-cwchoice-status]' );

test( 'a page sells two products, each with one form', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7', 'manual' );
	await store.publish( 'lamp@1', 'manual' );
	// The second form of the cable stays away.
	await store.addPage( 'build', `${ SHORTCODE }${ BLOCK }${ SHORTCODE }` );
	await page.goto( '/build/' );
	await expect( page.locator( 'form.cart' ) ).toHaveCount( 2 );

	const cable = configurator( page, 100 );
	await cable.getByLabel( /length/i ).selectOption( 'long' );
	await cable.locator( '#pa_finish' ).selectOption( 'black' );
	await cable.getByRole( 'spinbutton' ).last().fill( '2' );
	const lamp = configurator( page, 800 );
	await lamp.locator( '#pa_mount' ).selectOption( 'desk' );
	await lamp.locator( '#cwchoice-800-mounting' ).selectOption( 'fitted' );

	// Two cables at 40.00 with the long version at 9.00.
	await expect( total( page, 100 ) ).toHaveText( '$98.00' );
	await expect( total( page, 800 ) ).toHaveText( '$40.00' );
	await add( page, 100 );
	await expect( status( page, 100 ) ).toContainText( 'Added to your cart.' );
	await add( page, 800 );
	await expect( status( page, 800 ) ).toContainText( 'Added to your cart.' );
	expect( ( await groups( page ) ).map( ( g ) => g.subtotal ) ).toEqual( [
		9800, 4000,
	] );

	await page.setViewportSize( { width: 320, height: 800 } );
	await expect.poll( () => overflow( page ) ).toBe( 0 );
	await page.screenshot( {
		path: `test-results/screens/${ store.theme }-placed-320.png`,
		fullPage: true,
	} );
	await page.setViewportSize( { width: 1280, height: 800 } );
	await page.screenshot( {
		path: `test-results/screens/${ store.theme }-placed.png`,
		fullPage: true,
	} );
} );

test( 'the product page leads to the form, and an edit comes back to it', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7', 'manual' );
	await store.addPage( 'build', SHORTCODE );
	await page.goto( '/product/cab/' );
	await expect( page.locator( 'form.cart' ) ).toHaveCount( 0 );
	await page.screenshot( {
		path: `test-results/screens/${ store.theme }-elsewhere.png`,
		fullPage: true,
	} );
	// Themes may have another button for this product, which leads to its page.
	await page
		.locator( '.cwchoice-elsewhere' )
		.getByRole( 'link', { name: 'Configure' } )
		.click();
	await expect( page ).toHaveURL( /\/build\/$/ );

	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page, 100 ) ).toHaveText( '$121.20' );
	await button( page ).click();
	await expect( status( page, 100 ) ).toContainText( 'Added to your cart.' );

	await store.useCheckout( 'classic' );
	await page.goto( '/classic-cart/' );
	await page.getByRole( 'link', { name: 'Edit choices' } ).click();
	await expect( page ).toHaveURL( /\/build\/\?cwchoice_edit=/ );
	await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
		'BENCH'
	);
	await page.locator( '#cwchoice-100-sleeve' ).uncheck();
	await expect( total( page, 100 ) ).toHaveText( '$115.20' );
	await button( page ).click();
	await expect( page ).toHaveURL( /cart\/$/ );
	expect( await groups( page ) ).toMatchObject( [
		{ state: 'ok', subtotal: 11520 },
	] );
} );

test( 'without a page for the form nobody can buy, and everybody learns it', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7', 'manual' );

	for ( const form of store.theme === 'block'
		? ( [ 'classic', 'block' ] as const )
		: ( [ 'classic' ] as const ) ) {
		await store.useProductPage( form );
		await page.goto( '/product/cab/' );
		await expect(
			page.getByText( 'This product cannot be configured here' )
		).toBeVisible();
		await expect( button( page ) ).toHaveCount( 0 );
		await expect( page.getByText( 'Only staff' ) ).toHaveCount( 0 );
	}

	await page.goto(
		'/?add-to-cart=100&variation_id=101&attribute_pa_finish=black'
	);
	expect( await rows( page ) ).toEqual( [] );
	const answer = await page.request.post(
		'/?add-to-cart=100&variation_id=101&attribute_pa_finish=black'
	);
	expect( answer.ok() ).toBe( true );
	expect( await rows( page ) ).toEqual( [] );
} );

test( 'the form can stand in the text of the product page', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7', 'manual' );
	await store.describe(
		100,
		'<!-- wp:casoware-custom-choices/configurator /-->'
	);
	await page.goto( '/product/cab/' );
	await expect( page.locator( 'form.cart' ) ).toHaveCount( 1 );
	await expect(
		page.getByText( 'This product cannot be configured here' )
	).toBeHidden();
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page, 100 ) ).toHaveText( '$121.20' );
	await button( page ).click();
	await expect( status( page, 100 ) ).toContainText( 'Added to your cart.' );
} );

test.describe( 'without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'a placed form shows the price and buys on its page', async ( {
		page,
		store,
	} ) => {
		await store.publish( 'cable@7', 'manual' );
		await store.addPage( 'build', SHORTCODE );
		await page.goto( '/build/' );
		await chooseCable( page );
		await page.locator( '#pa_finish' ).selectOption( 'black' );
		await button( page ).click();
		await expect( page ).toHaveURL( /\/build\/\?cwchoice_review=/ );
		await expect( total( page, 100 ) ).toHaveText( '$121.20' );
		expect( await rows( page ) ).toEqual( [] );

		await button( page ).click();
		await expect(
			page.getByText( /added to your cart/i ).first()
		).toBeVisible();
		await expect( page ).toHaveURL( /\/build\// );
		expect( await rows( page ) ).toHaveLength( 5 );
	} );
} );
