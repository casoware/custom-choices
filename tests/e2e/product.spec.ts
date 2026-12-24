import AxeBuilder from '@axe-core/playwright';
import { opened, panel, saved, SCREEN } from './editor-steps';
import { logIn } from './shopper';
import { expect, test } from './store';

test.beforeEach( ( { page } ) => logIn( page, 'manager' ) );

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
	const { violations } = await new AxeBuilder( { page } )
		.include( '.cwchoice-dialog' )
		.analyze();
	expect( violations ).toEqual( [] );
	await create.click();
	await expect( dialog.getByText( 'Added: Woven sleeve' ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await saved( page );

	const { nodes } = JSON.parse( ( await opened( page ) ).document );
	const [ , { productId } ] = nodes[ 3 ].source.products;
	expect( productId ).toBeGreaterThan( 850 );
	await page.getByRole( 'button', { name: 'Publish…' } ).click();
	await dialog
		.getByRole( 'button', { name: 'Publish', exact: true } )
		.click();
	await expect( page.getByText( /^Published · \d+$/ ) ).toBeVisible();
} );
