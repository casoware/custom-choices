import { readFile } from 'node:fs/promises';
import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import { dropdown, dropdownsOf, FIELD, IMPORT, press } from './imports';
import { SCREEN } from './editor-steps';
import { logIn } from './shopper';
import { expect, test } from './store';

const Q13 = { tag: '@Q13' };

const WIDTHS = [ 1440, 782, 390 ];

/**
 * Nothing for axe to say, and nothing beside the screen, on a desk, a tablet and a phone.
 * @param page
 */
async function check( page: Page ): Promise< void > {
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		const { violations } = await new AxeBuilder( { page } )
			.include( '.cwchoice-import' )
			.analyze();
		expect( violations ).toEqual( [] );
		expect(
			await page.evaluate(
				() => document.documentElement.scrollWidth - window.innerWidth
			)
		).toBeLessThanOrEqual( 0 );
	}

	await page.setViewportSize( { width: 1440, height: 900 } );
}

const opened = ( page: Page, title: string ) =>
	expect(
		page.getByRole( 'heading', { level: 1, name: title } )
	).toBeVisible();

const status = ( page: Page ) =>
	page.locator( '.cwchoice-facts .cwchoice-badge' );

/**
 * Decide about the mat with its options "Base" and "Loose", approve and store the draft.
 *
 * @param page
 */
async function prepareMat( page: Page ): Promise< void > {
	await dropdownsOf( page, 850, [ dropdown() ] );
	await page.goto( IMPORT );
	await press( page, 'Right, there are none', 'The answer is saved' );
	await page.goto( `${ IMPORT }&host=850` );
	await page.getByLabel( 'What it is' ).selectOption( 'base' );
	await page
		.getByRole( 'group', { name: /^Loose/ } )
		.getByLabel( 'SKU, or #ID' )
		.fill( 'demo-clip' );
	await press( page, 'Save the decisions', 'The decisions are saved.' );
	await press( page, 'Approve', 'is approved' );
	await press(
		page,
		'Prepare the new options',
		'The new options are prepared'
	);
}

test(
	'dropdowns of the store become a definition and come back, by keyboard',
	Q13,
	async ( { page, browser } ) => {
		await logIn( page, 'manager' );
		const lamp = await dropdownsOf( page, 800, [
			dropdown( undefined, { required: 1, default: '0' } ),
		] );
		const mat = await dropdownsOf( page, 850, [ dropdown() ] );
		const enter = async ( name: string, message: string | RegExp ) => {
			await page
				.locator( '.cwchoice-import' )
				.getByRole( 'button', { name, exact: true } )
				.last()
				.focus();
			await page.keyboard.press( 'Enter' );
			await expect(
				page.locator( '.cwchoice-import .notice' )
			).toContainText( message );
		};

		// From the library to the list. The library is the marked entry of the menu.
		await page.goto( '/wp-admin/admin.php?page=casoware-custom-choices' );
		await page.getByRole( 'link', { name: /^Import dropdowns/ } ).click();
		await opened( page, 'Import dropdowns' );
		await expect(
			page.locator( '#adminmenu .current' ).last()
		).toContainText( 'Custom Choices' );
		await check( page );
		await enter( 'Right, there are none', 'The answer is saved' );
		await expect( page.locator( '.cwchoice-import' ) ).toContainText(
			'You have answered: Right, there are none'
		);
		await expect(
			page.getByRole( 'row', { name: /Demo Mat/ } )
		).toContainText( 'Not started' );

		// The decisions about the mat, and the same for the lamp.
		await page.getByRole( 'link', { name: 'Demo Mat' } ).focus();
		await page.keyboard.press( 'Enter' );
		await opened( page, 'Demo Mat' );
		await check( page );
		const base = page.getByRole( 'group', { name: /^Base/ } );
		const loose = page.getByRole( 'group', { name: /^Loose/ } );
		await expect( base.getByLabel( 'SKU, or #ID' ) ).toBeHidden();
		await base.getByLabel( 'What it is' ).focus();
		await page.keyboard.type( 'Comes' );
		await base.getByRole( 'checkbox', { name: /^The same for/ } ).focus();
		await page.keyboard.press( 'Space' );
		const found = page.waitForResponse( /products\/search/ );
		await loose.getByLabel( 'SKU, or #ID' ).focus();
		await page.keyboard.type( 'Demo Clip' );
		await found;
		await expect(
			page.locator( '#cwchoice-found option[value="#810"]' )
		).toHaveAttribute( 'label', 'Demo Clip · DEMO-CLIP · #810' );
		await enter( 'Save the decisions', 'There is no product with this' );
		await expect( page.locator( '.notice' ) ).toContainText(
			'The other decisions are saved.'
		);
		await expect( page.locator( '.notice' ) ).toContainText(
			'on 1 other product'
		);
		await loose.getByLabel( 'SKU, or #ID' ).fill( '#810' );
		await loose.getByRole( 'checkbox', { name: /^The same for/ } ).check();
		await enter( 'Save the decisions', 'The decisions are saved.' );
		await expect( loose ).toContainText( 'which is 3 now' );
		await expect( page.locator( '.cwchoice-import' ) ).toContainText(
			'All 6 prices are the same before and after.'
		);
		await page.getByText( 'Show the prices' ).focus();
		await page.keyboard.press( 'Enter' );
		await expect(
			page.getByRole( 'row', { name: /Loose/ } )
		).toContainText( '$13.00$13.00$26.00$26.00' );
		await check( page );
		await enter( 'Approve', 'Shoppers see no change' );
		await enter(
			'Prepare the new options',
			'Shoppers still see the old dropdowns'
		);
		await expect( status( page ) ).toHaveText( 'Prepared, not live' );

		// The list leads straight to the button that is next.
		await page.goto( IMPORT );
		await page.getByRole( 'link', { name: 'Go live' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect(
			page.getByRole( 'heading', { name: /^From the old dropdowns/ } )
		).toBeFocused();
		await expect( page.locator( '.cwchoice-steps .is-done' ) ).toHaveCount(
			4
		);

		// A shopper, who sees no difference until the switch.
		const visitor = await ( await browser.newContext() ).newPage();
		const field = visitor.getByLabel( /^Mounting hardware/ );
		await visitor.goto( '/?post_type=product&p=850' );
		await expect( field ).toHaveCount( 0 );
		await check( page );
		await enter( 'Go live with this product', 'The product is live' );
		await expect( status( page ) ).toHaveText( 'Live' );
		await check( page );
		expect( await dropdownsOf( page, 850 ) ).toBeUndefined();
		await visitor.reload();
		await field.selectOption( { index: 2 } );
		await expect( visitor.locator( '[data-cwchoice-total]' ) ).toHaveText(
			'$13.00'
		);

		await enter( 'Go back to the old dropdowns', 'exactly as they were' );
		expect( await dropdownsOf( page, 850 ) ).toEqual( mat );
		await visitor.reload();
		await expect( field ).toHaveCount( 0 );
		await expect( page.locator( '.cwchoice-history li' ) ).toHaveCount( 6 );

		// The lamp was decided along with it, and nothing else was done to it.
		await page.goto( IMPORT );
		await page.getByLabel( 'Select Demo Lamp' ).check();
		await enter( 'Approve the chosen products', '1 product is approved.' );
		await expect( page.getByLabel( 'Select Demo Lamp' ) ).toBeChecked();
		await enter(
			'Prepare the new options of the chosen products',
			'The new options of 1 product are prepared.'
		);
		await check( page );
		expect( await dropdownsOf( page, 800 ) ).toEqual( lamp );
	}
);

test(
	'a product file is read, or refused with the place of its error',
	Q13,
	async ( { page } ) => {
		await logIn( page, 'manager' );
		const file = 'tests/fixtures/import/products.csv';
		const text = await readFile( file, 'utf8' );
		const upload = async ( content: string ) => {
			await page.getByLabel( /^Product file/ ).setInputFiles( {
				name: 'products.csv',
				mimeType: 'text/csv',
				buffer: Buffer.from( content ),
			} );
			await page.getByRole( 'button', { name: 'Read the file' } ).click();
		};
		const notice = page.locator( '.cwchoice-import .notice' );
		await page.goto( IMPORT );
		await press( page, 'Read the file', 'Choose a file first.' );

		await upload( text.replace( `i:${ FIELD };`, 'd:9.0E+16;' ) );
		await expect( notice ).toContainText( 'An ID has lost digits' );
		await expect( notice ).toContainText(
			'(row 2, Meta: _product_addons, dropdown 1)'
		);
		await upload( text.replace( 'i:0;a:10:', 'i:0;O:8:""stdClass"":10:' ) );
		await expect( notice ).toContainText( 'program data' );
		await expect( page.locator( '.cwchoice-import' ) ).toContainText(
			'Now: the products of this store'
		);

		await upload( text );
		await expect( notice ).toContainText( 'It has 2 products' );
		await expect( page.locator( '.cwchoice-import' ) ).toContainText(
			'Now: the file products.csv'
		);
		await check( page );

		// A label that a spreadsheet would calculate stays a text there.
		await upload(
			text.replace( '""label"": ""Loose""', '""label"": ""=1+1""' )
		);
		const download = page.waitForEvent( 'download' );
		await page
			.getByRole( 'button', { name: 'Download as a table (CSV)' } )
			.click();
		const table = await readFile( await ( await download ).path(), 'utf8' );
		expect( table ).toContain( `"'=1+1"` );
		expect( table.trim().split( '\r\n' ) ).toHaveLength( 6 );
		const plan = page.waitForEvent( 'download' );
		await page
			.getByRole( 'button', { name: 'Download everything (JSON)' } )
			.click();
		const json = JSON.parse(
			await readFile( await ( await plan ).path(), 'utf8' )
		);
		expect( [
			json.version,
			json.source.format,
			json.hosts.length,
		] ).toEqual( [ 1, 'csv', 2 ] );

		await press(
			page,
			'Use the products of this store',
			'The products of this store are read.'
		);
		await expect(
			page.getByText( 'No product of this store has such dropdowns.' )
		).toBeVisible();
	}
);

test(
	'a part is created as a draft and has to be published',
	Q13,
	async ( { page } ) => {
		await logIn( page, 'manager' );
		await dropdownsOf( page, 850, [
			dropdown( [ [ 'Bracket', '2.50', 1 ] ] ),
		] );
		await page.goto( `${ IMPORT }&host=850` );
		const bracket = page.getByRole( 'group', { name: /^Bracket/ } );
		await bracket.getByText( 'There is no such product yet' ).click();
		await check( page );
		await expect(
			bracket.getByLabel( 'Name', { exact: true } )
		).toHaveValue( 'Bracket' );
		await bracket.getByLabel( 'SKU', { exact: true } ).fill( 'DEMO-CLIP' );
		await press(
			page,
			'Create a draft and choose it',
			'has this SKU already'
		);
		await bracket.getByText( 'There is no such product yet' ).click();
		await bracket
			.getByLabel( 'SKU', { exact: true } )
			.fill( 'DEMO-BRACKET' );
		await dropdownsOf( page, 850, [
			dropdown( [ [ 'Bracket', '2.75', 1 ] ] ),
		] );
		await press(
			page,
			'Create a draft and choose it',
			'have changed while you were reading'
		);

		// Nothing was created, so the SKU is still free.
		await bracket.getByText( 'There is no such product yet' ).click();
		await bracket
			.getByLabel( 'SKU', { exact: true } )
			.fill( 'DEMO-BRACKET' );
		await press(
			page,
			'Create a draft and choose it',
			'The decisions are saved.'
		);
		await expect( bracket ).toContainText( 'DEMO-BRACKET' );
		await press( page, 'Approve', 'is approved' );
		await press(
			page,
			'Prepare the new options',
			'The new options are prepared'
		);
		await expect( page.locator( '.cwchoice-import' ) ).toContainText(
			'Nobody has said yet whether there are global add-ons'
		);
		await press(
			page,
			'Go live with this product',
			'Nothing was changed.'
		);
		await expect( page.locator( '.notice' ) ).toContainText(
			'Nobody has said yet whether there are global add-ons'
		);
		await page.goto( IMPORT );
		await press( page, 'Right, there are none', 'The answer is saved' );

		// The approval named another answer.
		await page.goto( `${ IMPORT }&host=850` );
		await expect( status( page ) ).toHaveText(
			'Changed since the approval'
		);
		await press( page, 'Approve', 'is approved' );
		await press(
			page,
			'Prepare the new options',
			'The new options are prepared'
		);
		await press( page, 'Go live with this product', 'is still a draft' );
		expect( await dropdownsOf( page, 850 ) ).toHaveLength( 1 );
	}
);

test(
	'open carts are named before either way of the switch',
	Q13,
	async ( { page, browser, store } ) => {
		await logIn( page, 'manager' );
		await prepareMat( page );
		const visitor = await ( await browser.newContext() ).newPage();
		const add = visitor.locator( 'form.cart' ).getByRole( 'button', {
			name: /add to cart/i,
		} );
		await visitor.goto( '/?post_type=product&p=850' );
		await add.click();
		await expect( visitor.locator( 'body' ) ).toContainText( /added to/i );

		await page.reload();
		await page
			.getByRole( 'checkbox', { name: /^I know that 1 open cart/ } )
			.check();
		await check( page );
		await press( page, 'Go live with this product', 'The product is live' );

		const shopper = await ( await browser.newContext() ).newPage();
		await shopper.goto( '/?post_type=product&p=850' );
		await shopper
			.getByLabel( /^Mounting hardware/ )
			.selectOption( { index: 2 } );
		await expect( shopper.locator( '[data-cwchoice-total]' ) ).toHaveText(
			'$13.00'
		);
		await shopper
			.locator( 'form.cart' )
			.getByRole( 'button', { name: /add to cart/i } )
			.click();
		await expect( shopper.locator( 'body' ) ).toContainText( /added to/i );

		// The browser asks for the word, and so does the server.
		await page.reload();
		await page
			.getByRole( 'checkbox', { name: /^I know that 2 open carts/ } )
			.evaluate( ( box: HTMLInputElement ) => ( box.required = false ) );
		await press(
			page,
			'Go back to the old dropdowns',
			'2 open carts have'
		);
		await page
			.getByRole( 'checkbox', { name: /^I know that 2 open carts/ } )
			.check();
		await press(
			page,
			'Go back to the old dropdowns',
			'exactly as they were'
		);
		expect( await dropdownsOf( page, 850 ) ).toHaveLength( 1 );

		// The choices of the definition cannot be paid for any more.
		await shopper.goto( '/classic-checkout/' );
		await expect( shopper.getByRole( 'main' ) ).toContainText( 'cart' );
		await expect(
			shopper.getByRole( 'button', { name: /place order/i } )
		).toHaveCount( 0 );
		expect( await store.orders() ).toEqual( [] );
	}
);

test(
	'the forms work without the script and only for staff',
	Q13,
	async ( { page, browser, playwright } ) => {
		await logIn( page, 'manager' );
		await dropdownsOf( page, 850, [ dropdown() ] );
		const context = await browser.newContext( {
			javaScriptEnabled: false,
			storageState: await page.context().storageState(),
		} );
		const plain = await context.newPage();
		await plain.goto( `${ IMPORT }&host=850` );
		await plain.getByLabel( 'What it is' ).selectOption( 'part' );
		await plain.getByLabel( 'SKU, or #ID' ).first().fill( 'DEMO-FIT' );
		await plain
			.getByLabel( 'How the customer gets it' )
			.first()
			.selectOption( 'virtual' );
		await plain.getByLabel( 'SKU, or #ID' ).last().fill( 'DEMO-CLIP' );
		await plain
			.getByRole( 'button', { name: 'Save the decisions' } )
			.last()
			.click();
		await expect( plain.locator( '.notice' ) ).toContainText(
			'The decisions are saved.'
		);
		await expect(
			plain.getByRole( 'group', { name: /^Base/ } )
		).toContainText( 'DEMO-FIT' );

		// Half a form, as PHP leaves it when there are too many fields.
		const form = {
			action: 'cwchoice_import',
			do: 'decide',
			host: '850',
			_wpnonce: await plain
				.locator( 'form:has([value="decide"]) [name="_wpnonce"]' )
				.inputValue(),
		};
		const half = await page.request.post( '/wp-admin/admin-post.php', {
			form,
		} );
		expect( await half.text() ).toContain( 'did not arrive as a whole' );
		await page.goto( `${ IMPORT }&host=850` );
		await expect(
			page.getByRole( 'group', { name: /^Base/ } )
		).toContainText( 'DEMO-FIT' );

		// Without its nonce, and by somebody else.
		const forged = await page.request.post( '/wp-admin/admin-post.php', {
			form: { ...form, _wpnonce: 'none' },
		} );
		expect( forged.status() ).toBe( 403 );
		const stranger = await playwright.request.newContext( {
			baseURL: 'http://shop.test',
		} );
		const answer = await stranger.post( '/wp-admin/admin-post.php', {
			form,
		} );
		expect( answer.url() ).not.toContain(
			'casoware-custom-choices-import'
		);
		await stranger.dispose();
	}
);

test(
	'the editor names a product that still has old dropdowns',
	Q13,
	async ( { page, store } ) => {
		await store.publish( 'cable@7' );
		await store.useDouble( 'price_owner' );
		await logIn( page, 'manager' );
		await dropdownsOf( page, 100, [ dropdown() ] );
		await page.goto( `${ SCREEN }&definition=cable` );
		await page
			.getByRole( 'navigation', { name: 'Parts of the definition' } )
			.getByRole( 'button', { name: 'Add an adapter' } )
			.click();
		await page
			.getByLabel( 'Label', { exact: true } )
			.first()
			.fill( 'Adapters' );
		await page
			.getByText( '1 problem keeps this from being published' )
			.click();
		const problem = page
			.locator( '.cwchoice-issues li' )
			.filter( { hasText: 'Another plugin' } );
		await expect( problem ).toContainText(
			'Import its dropdowns, remove them there, or exclude the product from this definition.'
		);
		await expect( problem.getByRole( 'link' ) ).toHaveAttribute(
			'href',
			/post=100&action=edit/
		);
	}
);
