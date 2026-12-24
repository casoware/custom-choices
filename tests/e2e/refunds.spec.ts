import AxeBuilder from '@axe-core/playwright';
import type { Locator, Page } from '@playwright/test';
import {
	button,
	chooseCable,
	chooseFinish,
	fillCheckoutBlock,
	fillClassicCheckout,
	logIn,
	openCable,
} from './shopper';
import { expect, test, type Store } from './store';

// Two cables of 121.20 with 12.12 tax, paid by card, and refunded on the order screen of both order storages.

async function buyCable( page: Page, store: Store ): Promise< number > {
	await store.useDouble( 'gateway', 'paid' );
	await openCable( page, store, 'classic' );
	await chooseCable( page );
	await chooseFinish( page, 'classic', 'black' );
	await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$121.20'
	);
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);

	if ( store.theme === 'classic' ) {
		await page.goto( '/classic-checkout/' );
		await fillClassicCheckout( page );
		await page.getByText( 'Test payment' ).first().click();
		await page.locator( '#place_order' ).click();
	} else {
		await page.goto( '/checkout/' );
		await fillCheckoutBlock( page );
		await page.getByRole( 'radio', { name: 'Test payment' } ).check();
		await page.getByRole( 'button', { name: 'Place Order' } ).click();
	}

	await expect( page ).toHaveURL( /\/order-received\// );
	const [ order ] = await store.orders();
	return order?.id ?? 0;
}

async function openOrder( page: Page, store: Store, id: number ) {
	await page.goto(
		store.storage === 'hpos'
			? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }`
			: `/wp-admin/post.php?post=${ id }&action=edit`
	);
}

const panel = ( page: Page ) =>
	page.getByRole( 'region', { name: 'Refund configured product' } );

const opener = ( page: Page ) =>
	page.getByRole( 'button', { name: 'Refund configured product' } );

const field = ( page: Page, name: string ) =>
	panel( page ).getByLabel( `Units to return: ${ name }` );

const texts = async ( table: Locator ) =>
	( await table.locator( 'tr' ).allInnerTexts() ).map( ( row ) =>
		row.split( /\s*\t\s*/ ).join( ' | ' )
	);

async function expectAccessible( page: Page ): Promise< void > {
	const { violations } = await new AxeBuilder( { page } )
		.include( '.cwchoice-refund' )
		.analyze();
	expect( violations ).toEqual( [] );
}

test(
	'C20: staff refund one cable, and then what is left of it',
	{ tag: [ '@smoke', '@Q05' ] },
	async ( { page, store, browser, baseURL } ) => {
		const id = await buyCable( page, store );
		const context = await browser.newContext( { baseURL } );
		const staff = await context.newPage();
		await logIn( staff, 'manager' );
		await openOrder( staff, store, id );
		expect( await store.stock( 601 ) ).toBe( 3 );

		// With the keyboard alone.
		await opener( staff ).focus();
		await staff.keyboard.press( 'Enter' );
		await expect(
			panel( staff ).getByRole( 'heading', {
				name: 'Refund configured product',
			} )
		).toBeFocused();
		await expectAccessible( staff );
		await field( staff, 'Cab' ).focus();
		await staff.keyboard.press( 'Control+a' );
		await staff.keyboard.type( '1' );
		await expect( field( staff, 'Len Long' ) ).toHaveValue( '1' );
		await expect( field( staff, 'Sleeve Blk' ) ).toHaveValue( '1' );
		await expect( field( staff, 'Adapter' ) ).toHaveValue( '0' );
		await expect( field( staff, 'Label Set' ) ).toHaveCount( 0 );
		await staff.keyboard.press( 'Enter' );

		await expect(
			panel( staff ).getByRole( 'heading', {
				name: 'Preview of the refund',
			} )
		).toBeFocused();
		await expectAccessible( staff );
		expect( await texts( panel( staff ).getByRole( 'table' ) ) ).toEqual( [
			'Item | Units | Without tax | Tax | Total',
			'Cab - Black | 1 | $38.00 | $3.80 | $41.80',
			'Len Long | 1 | $9.00 | $0.90 | $9.90',
			'Sleeve Blk | 1 | $3.00 | $0.30 | $3.30',
			'Refund | $55.00',
		] );
		await expect( panel( staff ) ).toContainText(
			'Back into stock: Cab - Black × 1, Sleeve Blk × 1'
		);
		await expect( panel( staff ) ).toContainText(
			'Left of this product afterwards: $78.32'
		);
		await panel( staff )
			.getByRole( 'button', { name: 'Refund $55.00 via Test payment' } )
			.press( 'Enter' );
		await panel( staff )
			.getByRole( 'button', { name: 'Show the order' } )
			.click();
		await expect( staff.locator( '#order_refunds tr.refund' ) ).toHaveCount(
			1
		);
		expect( await store.stock( 601 ) ).toBe( 4 );
		expect( await store.log( 'gateway' ) ).toMatchObject( [
			{ event: 'charge' },
			{ event: 'refund', order: id, amount: '55.00' },
		] );

		// The last cable takes the label with it.
		await opener( staff ).click();
		await field( staff, 'Cab' ).fill( '1' );
		await panel( staff )
			.getByLabel( 'Put returned units back into stock' )
			.uncheck();
		await panel( staff ).getByRole( 'button', { name: 'Preview' } ).click();
		await expect( panel( staff ).locator( 'tfoot' ) ).toBeVisible();
		expect(
			( await texts( panel( staff ).getByRole( 'table' ) ) ).slice( 1 )
		).toEqual( [
			'Cab - Black | 1 | $38.00 | $3.80 | $41.80',
			'Len Long | 1 | $9.00 | $0.90 | $9.90',
			'Sleeve Blk | 1 | $3.00 | $0.30 | $3.30',
			'Label Set | 1 | $5.00 | $0.50 | $5.50',
			'Refund | $60.50',
		] );
		await expect( panel( staff ) ).toContainText(
			'Stock does not change.'
		);
		await panel( staff )
			.getByRole( 'button', { name: 'Refund $60.50 manually' } )
			.click();
		await panel( staff )
			.getByRole( 'button', { name: 'Show the order' } )
			.click();
		await expect( staff.locator( '#order_refunds tr.refund' ) ).toHaveCount(
			2
		);
		expect( await store.log( 'gateway' ) ).toHaveLength( 2 );
		expect( await store.stock( 601 ) ).toBe( 4 );
		await context.close();
	}
);

test( 'staff refund an amount, and see why something is not possible', async ( {
	page,
	store,
	browser,
	baseURL,
} ) => {
	const id = await buyCable( page, store );
	const context = await browser.newContext( { baseURL } );
	const staff = await context.newPage();
	await logIn( staff, 'manager' );
	await openOrder( staff, store, id );
	const saved: string[] = [];
	staff.on( 'request', ( request ) => {
		if (
			request.method() === 'POST' &&
			! request.url().includes( 'admin-ajax.php' )
		) {
			saved.push( request.url() );
		}
	} );

	await opener( staff ).click();
	await panel( staff ).getByRole( 'button', { name: 'Preview' } ).click();
	await expect( panel( staff ).getByRole( 'alert' ) ).toHaveText(
		'Enter at least one unit.'
	);
	await panel( staff ).getByLabel( 'An amount', { exact: true } ).check();
	await expect( field( staff, 'Cab' ) ).toBeDisabled();
	const amount = panel( staff ).getByLabel(
		'Amount in USD with tax, at most $133.32'
	);
	await amount.fill( '200' );
	await amount.press( 'Enter' );
	await expect( panel( staff ).getByRole( 'alert' ) ).toHaveText(
		'Enter an amount that is not larger than what is left.'
	);
	await amount.fill( '10' );
	await panel( staff ).getByLabel( 'Reason (optional)' ).fill( 'A scratch' );
	await panel( staff ).getByLabel( 'Reason (optional)' ).press( 'Enter' );
	await expect( panel( staff ).locator( 'tfoot' ) ).toContainText( '$10.00' );

	// Back keeps what was entered, and Cancel gives the buttons of WooCommerce back.
	await panel( staff ).getByRole( 'button', { name: 'Back' } ).click();
	await expect( amount ).toHaveValue( '10' );
	await panel( staff ).getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( panel( staff ) ).toHaveCount( 0 );
	await expect( opener( staff ) ).toBeFocused();

	await opener( staff ).click();
	await panel( staff ).getByLabel( 'An amount', { exact: true } ).check();
	await amount.fill( '10' );
	await panel( staff ).getByLabel( 'Reason (optional)' ).fill( 'A scratch' );
	await panel( staff ).getByRole( 'button', { name: 'Preview' } ).click();
	await panel( staff )
		.getByRole( 'button', { name: 'Refund $10.00 manually' } )
		.click();
	await panel( staff )
		.getByRole( 'button', { name: 'Show the order' } )
		.click();
	await expect( staff.locator( '#order_refunds' ) ).toContainText(
		'A scratch'
	);
	expect( saved ).toEqual( [] );

	// The refund of WooCommerce is still there, and what it does is recognized.
	await staff.getByRole( 'button', { name: 'Refund', exact: true } ).click();
	await staff
		.locator( '#order_line_items tr.item input.refund_line_total' )
		.first()
		.fill( '20' );
	await staff
		.locator( '#order_line_items tr.item input.refund_line_total' )
		.first()
		.press( 'Tab' );
	staff.once( 'dialog', ( dialog ) => dialog.accept() );
	await staff.getByRole( 'button', { name: /manually/ } ).click();
	await expect( staff.locator( '#order_refunds tr.refund' ) ).toHaveCount(
		2
	);
	await opener( staff ).click();
	await expect( panel( staff ) ).toContainText(
		'was made elsewhere and returned other amounts than its units had cost'
	);
	await expect( panel( staff ).getByRole( 'radio' ) ).toHaveCount( 1 );
	await expect( panel( staff ).getByRole( 'radio' ) ).toHaveAccessibleName(
		'Everything that is left, $103.32'
	);
	await expectAccessible( staff );
	await context.close();
} );
