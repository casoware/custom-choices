import { expect, type Locator, type Page, test } from '@playwright/test';
import {
	mouse,
	panel,
	saved,
	SCREEN,
	writeCable,
} from '../../tests/e2e/editor-steps';
import { logIn } from '../../tests/e2e/shopper';

/**
 * An image of everything between some elements.
 *
 * @param page
 * @param name
 * @param parts
 */
async function shoot(
	page: Page,
	name: string,
	...parts: Locator[]
): Promise< void > {
	const pad = 12;
	await page.mouse.move( 0, 0 );
	await page
		.locator( ':focus' )
		.evaluateAll( ( focused: HTMLElement[] ) =>
			focused.forEach( ( element ) => element.blur() )
		);
	await page.evaluate( () => window.scrollTo( 0, 0 ) );
	const boxes = await Promise.all(
		parts.map( ( part ) => part.boundingBox() )
	);
	const edges = boxes.flatMap( ( box ) => ( box ? [ box ] : [] ) );
	expect( edges ).toHaveLength( parts.length );
	const x = Math.max( 0, Math.min( ...edges.map( ( box ) => box.x ) ) - pad );
	const y = Math.max( 0, Math.min( ...edges.map( ( box ) => box.y ) ) - pad );
	await page.screenshot( {
		path: `test-results/images/${ name }.png`,
		fullPage: true,
		clip: {
			x,
			y,
			width:
				Math.max( ...edges.map( ( box ) => box.x + box.width ) ) +
				pad -
				x,
			height:
				Math.max( ...edges.map( ( box ) => box.y + box.height ) ) +
				pad -
				y,
		},
	} );
}

test( 'images of the first configuration', async ( { page } ) => {
	await logIn( page, 'manager' );
	await page.goto( SCREEN );
	const editor = page.locator( '#cwchoice-editor' );
	const outline = editor.getByRole( 'navigation' );
	const main = panel( page );
	const preview = editor.getByRole( 'region', { name: 'Preview' } );
	const open = ( name: string ) =>
		outline
			.getByRole( 'button', { name: new RegExp( `^${ name }` ) } )
			.click();

	const templates = editor.getByRole( 'link' );
	await expect( templates ).toHaveCount( 2 );
	await shoot(
		page,
		'first-library',
		editor.getByRole( 'heading', { level: 1 } ),
		templates.first(),
		templates.last()
	);

	await writeCable( page, mouse );
	await open( 'Where it applies' );
	await shoot(
		page,
		'first-targets',
		editor.getByLabel( 'Title for staff' ),
		outline,
		main
	);
	await open( 'Length' );
	await shoot( page, 'first-options', outline, main );
	await open( 'Add an adapter' );
	await shoot( page, 'first-products', main );

	await page.getByRole( 'button', { name: 'Add a rule' } ).click();
	await main
		.getByRole( 'region', { name: 'If' } )
		.getByRole( 'combobox' )
		.nth( 2 )
		.selectOption( 'Standard' );
	await main
		.getByRole( 'region', { name: 'Then' } )
		.getByRole( 'combobox' )
		.nth( 1 )
		.selectOption( { label: 'Sleeve' } );
	await main
		.getByLabel( 'Reason that the shopper reads' )
		.fill( 'Only the long cable has room for a sleeve.' );
	await saved( page );
	await shoot( page, 'first-rule', main );

	const black = preview.getByRole( 'option', {
		name: 'Patch Cable - Black',
	} );
	await preview
		.getByLabel( /^Variation/ )
		.selectOption( ( await black.getAttribute( 'value' ) ) ?? '' );
	await preview
		.getByLabel( /^Length/ )
		.selectOption( { label: 'Long + $9.00' } );
	await preview.getByRole( 'checkbox', { name: /^Sleeve/ } ).check();
	await preview.getByLabel( /^Label text/ ).fill( 'BENCH' );
	await preview.getByLabel( /^Add an adapter/ ).selectOption( { index: 1 } );
	await expect(
		preview.getByRole( 'table', { name: 'Parts' } ).getByRole( 'row' )
	).toHaveCount( 6 );
	await expect(
		preview.getByRole( 'row', { name: /^Total/ } )
	).toContainText( '$71.20' );
	await shoot(
		page,
		'first-preview',
		preview.getByRole( 'heading', { name: 'Preview' } ),
		preview.getByLabel( /^Variation/ ),
		preview.getByRole( 'button', { name: 'Save as the example' } )
	);

	await page.getByRole( 'button', { name: 'Publish…' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog.getByRole( 'table' ) ).toBeVisible();
	await dialog.screenshot( {
		path: 'test-results/images/first-publish.png',
	} );
	await dialog
		.getByRole( 'button', { name: 'Publish', exact: true } )
		.click();
	await expect( dialog ).toBeHidden();

	// A visitor, not somebody of the staff.
	await page.context().clearCookies();
	await page.goto( '/product/patch-cable/' );
	const form = page.locator( 'form.cart' );
	await form.locator( '#pa_finish' ).selectOption( 'black' );
	await form.getByLabel( /^Length/ ).selectOption( { index: 2 } );
	await form.getByRole( 'checkbox', { name: /^Sleeve/ } ).check();
	await form.getByRole( 'textbox', { name: 'Label text' } ).fill( 'BENCH' );
	await form
		.getByRole( 'checkbox', { name: /^Right-Angle Adapter/ } )
		.check();
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText( /^\$/ );
	await shoot( page, 'first-product', page.locator( '.summary' ) );
} );

/** It starts with the definition that the images before leave in the store. */
test( 'images of the product screen', async ( { page } ) => {
	await logIn( page, 'manager' );
	const box = page.locator( '#woocommerce-product-data' );
	const take = async ( name: string, part: Locator ) => {
		await page.mouse.move( 0, 0 );
		await part.screenshot( {
			path: `test-results/images/${ name }.png`,
		} );
	};
	const openTab = async ( id: number ) => {
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		await box.locator( '.cwchoice_tab a' ).click();
		await expect(
			box.getByRole( 'link', { name: 'Show in the library' } )
		).toHaveCount( 1 );
	};

	await openTab( 100 );
	await take( 'product-choices', box );
	await openTab( 601 );
	await take( 'product-used', box );

	await box.getByLabel( 'Sales channels' ).selectOption( 'Retail only' );
	await page.getByRole( 'button', { name: 'Update', exact: true } ).click();
	const dialog = page.getByRole( 'dialog' );
	await take( 'product-warning', dialog );
	await dialog.getByRole( 'button', { name: 'Go back' } ).click();
	await box.getByLabel( 'Sales channels' ).selectOption( 'Component only' );

	await box.getByRole( 'link', { name: 'Cable', exact: true } ).click();
	await page
		.getByRole( 'navigation', { name: 'Parts of the definition' } )
		.getByRole( 'button', { name: 'Add an adapter' } )
		.click();
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	await dialog.getByRole( 'searchbox' ).fill( 'Woven Sleeve' );
	await dialog.getByRole( 'button', { name: 'Create a product…' } ).click();
	await dialog.getByLabel( 'SKU' ).fill( 'SLEEVE-WOVEN' );
	await dialog.getByLabel( 'Price' ).fill( '4.50' );
	await take( 'product-create', dialog );
} );
