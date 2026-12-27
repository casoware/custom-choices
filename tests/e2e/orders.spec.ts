import type { Locator, Page } from '@playwright/test';
import {
	button,
	chooseCable,
	chooseFinish,
	logIn,
	openCable,
	placeOrder,
} from './shopper';
import { expect, test, type Store } from './store';

// The cable of C01 from the product page to the screens that show the order, in both themes with their own checkout.

const NAMES = [ 'Cab', 'Len Long', 'Sleeve Blk', 'Label Set', 'Adapter' ];
// What the answers add is a part of the cable for its customer.
const SHOWN = [ 'Cab', 'Adapter' ];

async function buyCable( page: Page, store: Store ): Promise< number > {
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
	return order?.id ?? 0;
}

/**
 * Host first with the answers, the accessory indented below it.
 *
 * @param table
 */
async function expectBuild( table: Locator ): Promise< void > {
	const rows = table.locator( 'tbody tr' ).filter( { hasText: '×' } );
	await expect( rows ).toHaveCount( SHOWN.length );
	await expect( rows ).toContainText( SHOWN );
	await expect( rows.first() ).toContainText( /Label text:\s*BENCH/ );

	const indents = await rows.evaluateAll( ( list ) =>
		list.map( ( row ) =>
			parseFloat(
				getComputedStyle( row.querySelector( 'td' ) as Element )
					.paddingInlineStart
			)
		)
	);
	expect( new Set( indents.slice( 1 ) ).size ).toBe( 1 );
	expect( indents[ 1 ] ).toBeGreaterThan( ( indents[ 0 ] ?? 0 ) + 10 );

	// Parts are not offered alone.
	await expect( rows.nth( 1 ).getByRole( 'link' ) ).toHaveCount( 0 );
}

test(
	'C01: the customer finds the build in the order',
	{ tag: '@smoke' },
	async ( { page, store } ) => {
		await logIn( page, 'customer' );
		const id = await buyCable( page, store );
		await expectBuild( page.locator( 'table' ).first() );

		await page.goto( `/my-account/view-order/${ id }/` );
		await expectBuild( page.locator( 'table' ).first() );

		const mail = await store.log( 'mail' );
		const receipt = mail.find( ( { to } ) =>
			String( to ).includes( 'alex@shop.test' )
		);
		await page.setContent( String( receipt?.message ) );
		const parts = page.locator( 'tr.cwchoice-part' );
		await expect( parts ).toHaveCount( 1 );
		await expect( parts.first().locator( 'td' ).first() ).toHaveCSS(
			'padding-left',
			'32px'
		);
		await expect(
			page.getByText( /Label text:\s*BENCH/ ).first()
		).toBeVisible();
	}
);

test(
	'C01: staff see the build with everything that was recorded',
	{ tag: '@smoke' },
	async ( { page, store, browser, baseURL } ) => {
		const id = await buyCable( page, store );
		const staff = await browser.newPage( { baseURL } );
		await logIn( staff, 'manager' );
		await staff.goto(
			store.storage === 'hpos'
				? `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }`
				: `/wp-admin/post.php?post=${ id }&action=edit`
		);

		const items = staff.locator( '#order_line_items' );
		await expect( items.locator( 'tr.item' ) ).toContainText( NAMES );
		await expect( items.locator( 'tr.cwchoice-part' ) ).toHaveCount( 4 );
		await expect( items.locator( 'tr.item' ).first() ).toContainText(
			/Label text:\s*BENCH/
		);
		const starts = await items
			.locator( 'tr.item .wc-order-item-name' )
			.evaluateAll( ( names ) =>
				names.map( ( name ) => name.getBoundingClientRect().left )
			);
		expect( starts[ 1 ] ).toBeGreaterThan( ( starts[ 0 ] ?? 0 ) + 10 );
		await expect( items ).toContainText( 'Installed in the main product' );
		await expect( items ).toContainText(
			'Choices: Definition cable@7, revision 7. Build '
		);
		await staff.close();
	}
);
