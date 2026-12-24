import type { Locator, Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { opened, panel, saved, SCREEN } from './editor-steps';
import { logIn } from './shopper';
import { expect, test } from './store';

test.beforeEach( ( { page } ) => logIn( page, 'manager' ) );

/**
 * Open the tab "Choices" of a product.
 *
 * @param page
 * @param id
 */
async function openTab( page: Page, id: number ): Promise< Locator > {
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	await page.locator( '.cwchoice_tab a' ).click();
	const tab = page.locator( '#cwchoice-product-data' );
	await expect( tab ).toBeVisible();
	return tab;
}

async function openVariation( page: Page, id: number ): Promise< Locator > {
	await page.locator( '.variations_tab a' ).click();
	const variation = page
		.locator( '.woocommerce_variation' )
		.filter( { hasText: `#${ id }` } );
	await variation.getByRole( 'link', { name: 'Edit' } ).click();
	return variation;
}

async function publish( page: Page ): Promise< void > {
	await page.getByRole( 'button', { name: 'Publish…' } ).click();
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Publish', exact: true } )
		.click();
	await expect( page.getByText( /^Published · \d+$/ ) ).toBeVisible();
}

/**
 * The question marks are the ones of WooCommerce.
 * @param page
 * @param selector
 */
const violationsIn = async ( page: Page, selector: string ) => {
	const { violations } = await new AxeBuilder( { page } )
		.include( selector )
		.exclude( '.woocommerce-help-tip' )
		.analyze();
	return violations;
};

test( 'a part that does not exist yet is created where it is needed', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await page.goto( `${ SCREEN }&definition=cable` );
	await page
		.getByRole( 'navigation', { name: 'Parts of the definition' } )
		.getByRole( 'button', { name: 'Add an adapter' } )
		.click();
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByRole( 'searchbox' ).fill( 'Woven sleeve' );
	await expect( dialog.getByText( 'Nothing found.' ) ).toBeVisible();
	await dialog.getByRole( 'button', { name: 'Create a product…' } ).click();

	// What was searched for is the name.
	await expect( dialog.getByLabel( 'Name' ) ).toHaveValue( 'Woven sleeve' );
	await expect( dialog.getByLabel( 'Name' ) ).toBeFocused();
	const create = dialog.getByRole( 'button', { name: 'Create and choose' } );
	await dialog.getByLabel( 'SKU' ).fill( 'SLEEVE-BLK' );
	await dialog.getByLabel( 'Price' ).fill( '4.50' );
	await create.click();
	await expect( dialog.getByLabel( 'SKU' ) ).toBeFocused();
	await expect( dialog.getByText( /has this SKU already/ ) ).toBeVisible();

	await dialog.getByLabel( 'SKU' ).fill( 'SLEEVE-WOVEN' );
	await dialog.getByLabel( 'Publish it now' ).check();
	const result = dialog.getByRole( 'region', {
		name: 'What will be created',
	} );
	await expect( result ).toContainText(
		'Woven sleeve · SLEEVE-WOVEN · $4.50'
	);
	await expect( result ).toContainText( 'Published' );
	expect( await violationsIn( page, '.cwchoice-dialog' ) ).toEqual( [] );
	await create.click();
	await expect( dialog.getByText( 'Added: Woven sleeve' ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await saved( page );

	const { nodes } = JSON.parse( ( await opened( page ) ).document );
	const [ , { productId } ] = nodes[ 3 ].source.products;
	expect( productId ).toBeGreaterThan( 850 );
	await publish( page );

	// The same definition for a second product.
	const kit = await openTab( page, 400 );
	await expect(
		kit.getByText( 'No definition is for this product yet.' )
	).toBeVisible();
	await kit.getByRole( 'button', { name: 'Attach a definition…' } ).click();
	await dialog.getByRole( 'searchbox' ).fill( 'cable' );
	expect( await violationsIn( page, '.cwchoice-dialog' ) ).toEqual( [] );
	await dialog
		.getByRole( 'button', { name: 'Attach: Definition cable@7' } )
		.click();
	await expect(
		dialog.getByText( /The shop shows it when you publish/ )
	).toBeVisible();
	await dialog.getByRole( 'button', { name: 'Close' } ).click();
	await expect(
		kit.getByText( 'This product · only in the draft' )
	).toBeVisible();
	await kit.getByRole( 'link', { name: /cable/ } ).click();
	await publish( page );

	const sleeve = await openTab( page, productId );
	const uses = sleeve.getByRole( 'region', { name: 'Where used' } );
	await expect( uses.getByText( 'On: Cab, Kit' ) ).toBeVisible();
	await expect(
		uses.getByText( 'Add an adapter · 90% of its price' )
	).toBeVisible();
	expect( await violationsIn( page, '#cwchoice-product-data' ) ).toEqual(
		[]
	);
	await uses.getByRole( 'link', { name: 'Show in the library' } ).click();
	await expect( page.getByRole( 'row', { name: /cable/ } ) ).toBeVisible();
} );

test( 'the sales channels of a product and of a variation are stored', async ( {
	page,
} ) => {
	const tab = await openTab( page, 100 );
	await tab
		.getByLabel( 'Sales channels' )
		.selectOption( 'Both: also allow in configurations' );
	const variation = await openVariation( page, 102 );
	await variation
		.getByLabel( 'Sales channels' )
		.selectOption( 'Component only' );
	await page.getByRole( 'button', { name: 'Update', exact: true } ).click();
	await expect(
		page.getByText( /^Product (updated|published)/ )
	).toBeVisible();

	await expect(
		( await openTab( page, 100 ) ).getByLabel( 'Sales channels' )
	).toHaveValue( 'both' );
	await expect(
		( await openVariation( page, 102 ) ).getByLabel( 'Sales channels' )
	).toHaveValue( 'component_only' );
	await expect(
		( await openVariation( page, 101 ) ).getByLabel( 'Sales channels' )
	).toHaveValue( '' );
} );

test( 'nothing is attached from the results of an earlier search', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await store.publish( 'lamp@1' );
	let answer = () => {};
	const isAnswered = new Promise< void >( ( resolve ) => {
		answer = resolve;
	} );
	await page.route( /definitions\?.*search=lamp/, async ( route ) => {
		await isAnswered;
		await route.continue();
	} );
	await page.route( /definitions\?.*search=none/, ( route ) =>
		route.abort()
	);
	const kit = await openTab( page, 400 );
	await kit.getByRole( 'button', { name: 'Attach a definition…' } ).click();
	const dialog = page.getByRole( 'dialog' );
	const search = dialog.getByRole( 'searchbox' );
	const list = dialog.locator( '.cwchoice-rows' );
	const row = ( name: string ) =>
		dialog.getByRole( 'button', { name: `Attach: Definition ${ name }` } );
	await expect( row( 'cable@7' ) ).toBeVisible();
	const changes: string[] = [];
	page.on( 'request', ( request ) => {
		if (
			request.method() !== 'GET' &&
			/definitions/.test( request.url() )
		) {
			changes.push( request.url() );
		}
	} );

	await search.fill( 'lamp' );
	expect( await list.getAttribute( 'inert' ) ).not.toBeNull();
	const place = await row( 'cable@7' ).boundingBox();
	await page.mouse.click( ( place?.x ?? 0 ) + 5, ( place?.y ?? 0 ) + 5 );
	await search.focus();
	await page.keyboard.press( 'Tab' );
	expect(
		await list.evaluate( ( element ) =>
			element.contains( element.ownerDocument.activeElement )
		)
	).toBe( false );
	await search.focus();

	answer();
	await expect( row( 'cable@7' ) ).toHaveCount( 0 );
	await expect( row( 'lamp@1' ) ).toBeVisible();
	await expect( search ).toBeFocused();
	expect( changes ).toEqual( [] );

	// A search that fails says so, and leaves nothing from before.
	await search.fill( 'none' );
	await expect( dialog.getByRole( 'listitem' ) ).toHaveCount( 0 );
	await expect( dialog.getByRole( 'status' ) ).toContainText( /[a-z]{3}/ );
	await search.fill( 'cable' );
	await row( 'cable@7' ).click();
	await expect(
		dialog.getByText( /The shop shows it when you publish/ )
	).toBeVisible();
} );

test( 'a product starts new definitions for itself', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	const tab = await openTab( page, 500 );
	await tab.getByRole( 'button', { name: 'Copy a definition…' } ).click();
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: /^Copy: / } )
		.click();
	await expect( page.getByLabel( 'Title for staff' ) ).toHaveValue(
		/for product 500$/
	);
	const { targets, nodes } = JSON.parse( ( await opened( page ) ).document );
	expect( targets ).toEqual( {
		include: [ { productId: 500 } ],
		exclude: [],
	} );
	expect( nodes ).toHaveLength( 4 );

	await (
		await openTab( page, 500 )
	)
		.getByRole( 'link', { name: 'Recommend accessories' } )
		.click();
	await expect( page.getByLabel( 'Title for staff' ) ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: /^Where it applies/ } )
	).toBeVisible();
	expect( page.url() ).toContain( 'template=accessories&product=500' );
} );

test( 'whoever harms a published definition is asked before, and told after', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	const tab = await openTab( page, 601 );
	const dialog = page.getByRole( 'dialog', {
		name: 'Published choices need this product',
	} );
	const update = page.getByRole( 'button', { name: 'Update', exact: true } );

	// No, after all.
	await tab.getByLabel( 'Sales channels' ).selectOption( 'Retail only' );
	await update.click();
	await expect( dialog ).toContainText( 'On: Cab · Sleeve' );
	await expect( dialog ).toContainText( 'not be approved as a part' );
	await expect(
		dialog.getByRole( 'button', { name: 'Go back' } )
	).toBeFocused();
	expect( await violationsIn( page, '.cwchoice-dialog' ) ).toEqual( [] );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toHaveCount( 0 );
	await expect( update ).toBeEnabled();

	// A harmless change is saved at once.
	await tab
		.getByLabel( 'Sales channels' )
		.selectOption( 'Both: also allow in configurations' );
	await update.click();
	await expect( page.getByText( /^Product updated/ ) ).toBeVisible();

	// The link to the trash asks too.
	await page.getByRole( 'link', { name: 'Move to Trash' } ).click();
	await expect( dialog ).toContainText( 'It will be gone' );
	await dialog
		.getByRole( 'button', { name: 'Move to Trash anyway' } )
		.click();
	await expect(
		page.getByText( /^1 product moved to the Trash/ )
	).toBeVisible();
	const notice = page.locator( '.notice' ).filter( {
		hasText: 'Published choices need products that no longer fit.',
	} );
	await expect( notice ).toContainText( 'Sleeve Blk: it is gone' );
	await page.getByRole( 'link', { name: 'Undo' } ).click();
	await expect( notice ).toHaveCount( 0 );
} );

test( 'a quick edit and the list of products say what they broke', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await page.goto( '/wp-admin/edit.php?post_type=product&s=SLEEVE' );
	const row = page.locator( '#post-601' );
	await row.hover();
	await row.getByRole( 'button', { name: /^Quick edit/ } ).click();
	const form = page.locator( '#edit-601' );
	await form.locator( 'select[name="_status"]' ).selectOption( 'draft' );
	await form.getByRole( 'button', { name: 'Update' } ).click();
	await expect( row ).toContainText( 'Breaks published choices' );
} );

test( 'a variation that is needed is not removed by accident', async ( {
	page,
	store,
} ) => {
	await store.publish( 'kit@2' );
	const native: string[] = [];
	page.on( 'dialog', ( question ) => {
		native.push( question.message() );
		void question.dismiss();
	} );
	await openTab( page, 200 );
	const variation = await openVariation( page, 201 );
	await variation.getByLabel( 'Sales channels' ).selectOption( 'Disabled' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( 'not be approved as a part' );
	await dialog.getByRole( 'button', { name: 'Go back' } ).click();

	await variation.getByRole( 'link', { name: 'Remove' } ).click();
	await expect( dialog ).toContainText( 'It will be gone' );
	expect( native ).toEqual( [] );
	await dialog.getByRole( 'button', { name: 'Remove anyway' } ).click();
	// Now WooCommerce asks its own question.
	await expect
		.poll( () => native.at( -1 ) )
		.toMatch( /remove this variation/ );

	await variation.getByLabel( 'Sales channels' ).selectOption( 'Disabled' );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await dialog.getByRole( 'button', { name: 'Save anyway' } ).click();
	await expect(
		( await openVariation( page, 201 ) ).getByLabel( 'Sales channels' )
	).toHaveValue( 'disabled' );
	await page.reload();
	await expect(
		page.locator( '.notice' ).filter( { hasText: 'Published choices' } )
	).toBeVisible();
} );
