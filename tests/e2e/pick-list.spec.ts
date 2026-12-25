import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import {
	button,
	chooseCable,
	chooseFinish,
	logIn,
	openCable,
	placeOrder,
} from './shopper';
import { expect, test } from './store';

// The cable of C01, from the list of orders in both storages to the paper on the bench.

const texts = async ( page: Page, section: string ) =>
	( await page.locator( `${ section } tbody tr` ).allInnerTexts() ).map(
		( row ) => row.split( /\s*[\t\n]\s*/ ).join( ' | ' )
	);

test(
	'staff choose orders and print what to pick and to build',
	{ tag: '@smoke' },
	async ( { page, store, browser, baseURL } ) => {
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
		await placeOrder( page, store.theme );
		const [ order ] = await store.orders();
		const id = order?.id ?? 0;

		const context = await browser.newContext( { baseURL } );
		const staff = await context.newPage();
		await logIn( staff, 'manager' );
		await staff.goto(
			store.storage === 'hpos'
				? '/wp-admin/admin.php?page=wc-orders'
				: '/wp-admin/edit.php?post_type=shop_order'
		);
		await staff
			.locator( `input[type="checkbox"][value="${ id }"]` )
			.check();
		await staff
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'Pick lists and build sheets' );
		await staff.locator( '#doaction' ).click();

		await expect(
			staff.getByRole( 'heading', { name: `Order #${ id }` } )
		).toBeVisible();
		expect( await texts( staff, '.cwchoice-order' ) ).toEqual( [
			'2 | CAB-BLK | Cab - Black | Finish: Black | Main product',
			'2 | SLEEVE-BLK | Sleeve Blk | Cab - Black: Sleeve | Installed in the main product',
			'1 | ADAPTER | Adapter | Cab - Black: Add an adapter (offer) | Supplied separately',
		] );
		await expect(
			staff.getByRole( 'heading', { name: 'Build sheet: Cab - Black' } )
		).toBeVisible();
		expect( await texts( staff, '.cwchoice-build' ) ).toEqual( [
			'2 | CAB-BLK | Cab - Black | Finish: Black | Main product',
			'2 | 1 each | LEN-LONG | Len Long | length | Service',
			'2 | 1 each | SLEEVE-BLK | Sleeve Blk | Sleeve | Installed in the main product',
			'1 | once | LABEL-SET | Label Set | Label text (setup) | Service',
			'1 | once | ADAPTER | Adapter | Add an adapter (offer) | Supplied separately',
			'Length | Long',
			'Sleeve | Yes',
			'Label text | BENCH',
		] );
		const { violations } = await new AxeBuilder( { page: staff } )
			.include( '.cwchoice-pick-list' )
			.analyze();
		expect( violations ).toEqual( [] );

		const download = staff.waitForEvent( 'download' );
		await staff.getByRole( 'link', { name: 'Download CSV' } ).click();
		expect( ( await download ).suggestedFilename() ).toMatch(
			/^pick-list-[\d-]+\.csv$/
		);

		// Nothing else of the screen is on paper, and each sheet starts a page of its own.
		await staff
			.getByLabel( 'Print each order and build on its own page' )
			.check();
		await staff.getByLabel( 'Show' ).selectOption( 'Pick lists' );
		await staff.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( staff.locator( '.cwchoice-build' ) ).toHaveCount( 0 );
		await staff
			.getByLabel( 'Show' )
			.selectOption( 'Pick lists and build sheets' );
		await staff.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( staff.locator( '.cwchoice-build' ) ).toHaveCount( 1 );
		await staff.evaluate( () => {
			window.print = () => {
				document.title = 'printed';
			};
		} );
		await staff.getByRole( 'button', { name: 'Print' } ).click();
		await expect( staff ).toHaveTitle( 'printed' );
		await staff.emulateMedia( { media: 'print' } );

		for ( const hidden of [
			'#adminmenumain',
			'#wpadminbar',
			'#wpfooter',
			'.cwchoice-tools',
		] ) {
			await expect( staff.locator( hidden ) ).toBeHidden();
		}

		await expect( staff.locator( '.cwchoice-build' ) ).toHaveCSS(
			'break-before',
			'page'
		);
		await staff.emulateMedia( { media: 'screen' } );

		// The order screen has a way to the same page, as long as the order waits.
		await staff.goto(
			store.storage === 'hpos'
				? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }`
				: `/wp-admin/post.php?post=${ id }&action=edit`
		);
		await staff
			.locator( '#woocommerce-order-items' )
			.getByRole( 'link', { name: 'Pick list' } )
			.click();
		await expect(
			staff.getByRole( 'heading', { name: `Order #${ id }` } )
		).toBeVisible();
		await context.close();
	}
);
