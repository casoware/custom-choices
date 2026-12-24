import type { Browser, BrowserContext, Page } from '@playwright/test';
import { CartPage } from './carts';
import { openStaff, type StoredOrder } from './record';
import {
	button,
	chooseCable,
	chooseFinish,
	groups,
	logIn,
	placeOrder,
} from './shopper';
import { expect, test, type Store } from './store';

/*
 * Gate Q02: two builds of one product that differ in their label, and an adapter bought on its own beside them. The
 * first build is edited, the page loaded again, the shopper logs in with a saved cart, removes the first build and
 * takes it back, and pays. At each step the other build and the adapter are what they were, in every field that the
 * Store API has about them, and in the order, in every field that staff can read.
 */

const ADAPTER = 300;
const MAT = 850;

interface Row {
	id: number;
	quantity: number;
	extensions: { 'casoware-custom-choices'?: { groupId?: string } };
}

interface Cart {
	items: Row[];
	extensions: { 'casoware-custom-choices': { groups: { id: string }[] } };
}

/**
 * The cart of the shopper of this page. A shopper who is logged in needs the nonce of WordPress to read it.
 *
 * @param page
 */
async function cartOf( page: Page ): Promise< Cart > {
	const nonce = await page.request.get(
		'/wp-admin/admin-ajax.php?action=rest-nonce'
	);
	const response = await page.request.get( '/wp-json/wc/store/v1/cart', {
		headers: nonce.ok() ? { 'X-WP-Nonce': await nonce.text() } : {},
	} );
	return response.json();
}

const groupOfRow = ( row: Row ) =>
	row.extensions[ 'casoware-custom-choices' ]?.groupId;

/**
 * What the edits and removals are not about: the rows and the entry of the other build, and the row of the adapter
 * that was bought on its own.
 *
 * @param cart
 * @param other ID of the other build.
 */
function others( cart: Cart, other: string ) {
	return {
		build: cart.items.filter( ( row ) => groupOfRow( row ) === other ),
		entry: cart.extensions[ 'casoware-custom-choices' ].groups.find(
			( group ) => group.id === other
		),
		retail: cart.items.filter(
			( row ) => ! groupOfRow( row ) && row.id === ADAPTER
		),
	};
}

/**
 * A cable with everything, with this label.
 *
 * @param page
 * @param label
 */
async function buildCable( page: Page, label: string ): Promise< void > {
	await page.goto( '/product/cab/' );
	await chooseCable( page );
	await page.locator( '#cwchoice-100-label' ).fill( label );
	await chooseFinish( page, 'classic', 'black' );
	await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$121.20'
	);
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
}

/**
 * The product page with the definitions, and the two builds with the adapter beside them.
 *
 * @param page
 * @return The IDs of the builds.
 */
async function buildBoth( page: Page ): Promise< [ string, string ] > {
	await buildCable( page, 'ONE' );
	await buildCable( page, 'TWO' );
	await page.goto( `/?add-to-cart=${ ADAPTER }` );
	const [ first, second ] = await groups( page );
	return [ first?.id as string, second?.id as string ];
}

async function arrange( store: Store ): Promise< void > {
	await store.useCheckout( store.theme );
	await store.useProductPage( 'classic' );
	await store.publish( 'cable@7' );
	await store.publish( 'lamp@1' );
}

/**
 * A browser of its own, such as another device.
 *
 * @param browser
 * @param baseURL
 */
async function device(
	browser: Browser,
	baseURL: string | undefined
): Promise< { context: BrowserContext; page: Page } > {
	const context = await browser.newContext( { baseURL } );
	return { context, page: await context.newPage() };
}

/**
 * The customer has a configured lamp and a mat in the cart that is saved with the account.
 *
 * @param browser
 * @param baseURL
 */
async function saveACart(
	browser: Browser,
	baseURL: string | undefined
): Promise< void > {
	const { context, page } = await device( browser, baseURL );
	await logIn( page, 'customer' );
	await page.goto( '/product/demo-lamp/' );
	await page.locator( '#pa_mount' ).selectOption( 'desk' );
	await page.locator( '#cwchoice-800-mounting' ).selectOption( 'fitted' );
	await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$40.00'
	);
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
	await page.goto( `/?add-to-cart=${ MAT }` );
	await context.close();
}

/**
 * The rows of one build and of the adapter in the only order, without the IDs that every order gives its items.
 *
 * @param browser
 * @param baseURL
 * @param build
 */
async function ordered(
	browser: Browser,
	baseURL: string | undefined,
	build: string
): Promise< { build: unknown[]; snapshot: unknown; retail: unknown[] } > {
	const staff = await openStaff( browser, baseURL );
	const orders = await staff.get< StoredOrder[] >( 'orders' );
	await staff.close();
	expect( orders ).toHaveLength( 1 );
	const order = orders[ 0 ] as StoredOrder;

	const read = JSON.parse(
		JSON.stringify( order ).replaceAll( build, '<build>' )
	) as StoredOrder;
	const rows = read.line_items.map(
		( { id, meta_data: meta, ...item } ) => ( {
			...item,
			meta_data: meta.map( ( { key, value } ) => ( { key, value } ) ),
		} )
	);
	const groupOfItem = ( item: ( typeof rows )[ number ] ) =>
		item.meta_data.find( ( { key } ) => key === '_cwchoice_group' )
			?.value as { group: string } | undefined;
	const snapshot = read.meta_data.find(
		( { key } ) => key === '_cwchoice_snapshot_<build>'
	);

	return {
		build: rows.filter(
			( item ) => groupOfItem( item )?.group === '<build>'
		),
		snapshot: JSON.parse( snapshot?.value as string ),
		retail: rows.filter(
			( item ) => ! groupOfItem( item ) && item.product_id === ADAPTER
		),
	};
}

test(
	'two builds and a retail adapter stay apart through an edit, a reload, a login, an undo and the checkout',
	{ tag: '@Q02' },
	async ( { page, store, browser, baseURL } ) => {
		// What the second build and the adapter become in an order when nothing else happens to them.
		await arrange( store );
		await logIn( page, 'customer' );
		await buildCable( page, 'TWO' );
		await page.goto( `/?add-to-cart=${ ADAPTER }` );
		const [ alone ] = await groups( page );
		await placeOrder( page, store.theme );
		const untouched = await ordered(
			browser,
			baseURL,
			alone?.id as string
		);
		expect( untouched.build ).toHaveLength( 5 );
		expect( untouched.retail ).toHaveLength( 1 );

		await store.reset();
		await page.context().clearCookies();
		await arrange( store );
		await saveACart( browser, baseURL );

		// A guest builds both.
		const [ first, second ] = await buildBoth( page );
		let shown = new CartPage( page, store.theme );
		await shown.open( store );
		const before = others( await cartOf( page ), second );
		expect( before.build ).toHaveLength( 5 );
		expect( before.retail ).toHaveLength( 1 );
		expect( before.retail[ 0 ]?.quantity ).toBe( 1 );

		const unchanged = async ( on: Page, step: string ) =>
			expect( others( await cartOf( on ), second ), step ).toStrictEqual(
				before
			);
		const mine = async ( on: Page ) =>
			( await cartOf( on ) ).items.filter(
				( row ) => groupOfRow( row ) === first
			);

		// The first build gets another label and loses its adapter.
		await shown
			.row( 'Cab' )
			.first()
			.getByRole( 'link', { name: 'Edit choices' } )
			.click();
		await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
			'ONE'
		);
		await page.locator( '#cwchoice-100-label' ).fill( 'THREE' );
		await page
			.locator( '[data-cwchoice-control="offer"] input[type="checkbox"]' )
			.first()
			.uncheck();
		await expect( page.locator( '[data-cwchoice-total]' ) ).toHaveText(
			'$109.00'
		);
		await button( page ).click();
		await expect( page ).toHaveURL( /\/(classic-)?cart\// );
		expect( await mine( page ) ).toHaveLength( 4 );
		await unchanged( page, 'after the edit' );

		await page.reload();
		await expect( shown.rows().first() ).toBeVisible();
		await unchanged( page, 'after a reload' );

		// The saved cart of the account joins what the guest has.
		await logIn( page, 'customer' );
		await shown.open( store );
		await expect( shown.row( 'Demo Lamp' ) ).toHaveCount( 1 );
		await expect( shown.row( 'Demo Mat' ) ).toHaveCount( 1 );
		expect( await mine( page ) ).toHaveLength( 4 );
		await unchanged( page, 'after the login' );

		// And the whole of it is there for the next device.
		const other = await device( browser, baseURL );
		await logIn( other.page, 'customer' );
		shown = new CartPage( other.page, store.theme );
		await shown.open( store );
		await expect( shown.row( 'Cab' ) ).toHaveCount( 2 );
		await unchanged( other.page, 'on another device' );

		await shown
			.remover( shown.row( 'Cab' ).filter( { hasText: 'THREE' } ) )
			.click();
		await expect( shown.row( 'Cab' ) ).toHaveCount( 1 );
		expect( await mine( other.page ) ).toEqual( [] );
		await unchanged( other.page, 'after the removal' );

		await shown.undo().click();
		await expect( shown.row( 'Cab' ) ).toHaveCount( 2 );
		expect( await mine( other.page ) ).toHaveLength( 4 );
		await unchanged( other.page, 'after the undo' );

		await placeOrder( other.page, store.theme );
		await other.context.close();
		expect( await ordered( browser, baseURL, second ) ).toStrictEqual(
			untouched
		);
	}
);
