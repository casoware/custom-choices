import { readFileSync } from 'node:fs';
import type { Browser, Page } from '@playwright/test';
import suite from '../fixtures/BUILDER-CASES.json';
import {
	comparable,
	groupOf,
	openStaff,
	withoutAttribution,
	type StoredOrder,
} from './record';
import {
	button,
	chooseCable,
	chooseFinish,
	FORMS,
	groups,
	logIn,
	openCable,
	placeOrder,
	rows,
	type FormKind,
} from './shopper';
import { expect, test, type Store } from './store';
import { StoreApi } from './store-api';

/*
 * C01, C02, C05 and C06 on every purchase path, as a guest and logged in: the forms of the theme of the store, then the
 * checkout that goes with it (classic theme to the classic checkout, block theme to the Checkout block). C01 and C06 are
 * the purchase of gate Q01 and run on two more surfaces: the classic theme with the Checkout block, and the Store API
 * alone, without any page of the shop.
 *
 * The two themes run in two stores, so no test can read both. Each flow compares its stored order with one committed
 * record of the vector in tests/e2e/records, field by field (record.ts says what is left out). All flows that match one
 * record match each other. A record alone could be equally wrong everywhere, so each flow also compares its order with
 * the amounts, rows, answers and stock of the vector itself.
 */

interface Selection {
	hostId: number;
	variationId: number;
	attributes: Record< string, string >;
	quantity: number;
	definitionRevision: string;
	answers: Record< string, unknown >;
	choices: { path: string; productId: number; units: number }[];
}

interface Vector {
	id: string;
	input: Selection;
	expect: {
		preCouponSubtotal: number;
		lines: Record< string, number >;
		demand: Record< string, number >;
		rows: [ string, number, number, number ][];
		answers?: Record< string, unknown >;
		error?: string;
		path?: string;
	};
}

const SHOPPERS = [ 'guest', 'customer' ] as const;
const vector = ( id: string ): Vector =>
	( suite.cases as unknown as Vector[] ).find(
		( entry ) => entry.id === id
	) as Vector;
/**
 * The stored order of a vector as every flow has to leave it. A difference names the field.
 *
 * @param id Of the vector.
 */
const record = ( id: string ): Record< string, unknown > =>
	JSON.parse( readFileSync( `tests/e2e/records/${ id }.json`, 'utf8' ) );
const catalog = suite.catalog as unknown as Record<
	string,
	{ stock?: number }
>;

// tests/env/seed.php: 10 percent tax in Illinois, and a flat rate of 12.00 without tax.
const TAX_PERCENT = 10;
const SHIPPING = 1200;

const minor = ( amount: string ) => Math.round( Number( amount ) * 100 );
const money = ( amount: number ) => `$${ ( amount / 100 ).toFixed( 2 ) }`;
const total = ( page: Page ) => page.locator( '[data-cwchoice-total]' );

/**
 * The cable as the vector asks for it, in the form of the page. The label and the adapter are as in C01 before.
 *
 * @param page
 * @param store
 * @param form
 * @param input
 */
async function choose(
	page: Page,
	store: Store,
	form: FormKind,
	input: Selection
): Promise< void > {
	await openCable( page, store, form );
	await chooseCable( page );

	if ( ! ( 'length' in input.answers ) ) {
		await page.getByLabel( /length/i ).selectOption( '' );
	}

	if ( ! ( 'label' in input.answers ) ) {
		await page.locator( '#cwchoice-100-label' ).fill( '' );
	}

	if ( input.choices.length === 0 ) {
		await page
			.locator( '[data-cwchoice-control="offer"] input[type="checkbox"]' )
			.first()
			.uncheck();
	}

	await chooseFinish( page, form, input.attributes.pa_finish as string );
}

/**
 * Add what is in the form to the cart, once the form shows this price.
 *
 * @param page
 * @param amount In cents.
 */
async function buy( page: Page, amount: number ): Promise< void > {
	await expect( total( page ) ).toHaveText( money( amount ) );
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
}

/**
 * C05: back to the product page with the group, and take out the sleeve.
 *
 * @param page
 * @param amount What the edited group costs.
 */
async function editOutSleeve( page: Page, amount: number ): Promise< void > {
	const [ group ] = await groups( page );
	await page.goto( `/product/cab/?cwchoice_edit=${ group?.id }` );
	await expect( page.locator( '#cwchoice-100-label' ) ).toHaveValue(
		'BENCH'
	);
	// The block replaces its text when it has the cart.
	await page.waitForLoadState( 'networkidle' );
	await expect( button( page ) ).toHaveText( /update cart/i );
	await page.locator( '#cwchoice-100-sleeve' ).uncheck();
	await expect( total( page ) ).toHaveText( money( amount ) );
	await button( page ).click();
	await expect( page ).toHaveURL( /\/(classic-)?cart\// );
}

/**
 * The stored order against the vector: what the customer got, what it cost, what was recorded.
 *
 * @param order
 * @param entry
 * @param revision Of the group: 2 after the edit of C05.
 */
function expectTheVector(
	order: StoredOrder,
	entry: Vector,
	revision: number
): void {
	const { expect: wanted, input } = entry;
	const answers = wanted.answers ?? input.answers;
	const tax = ( amount: number ) => ( amount * TAX_PERCENT ) / 100;
	const lineTax = wanted.rows.reduce(
		( sum, [ , , , amount ] ) => sum + tax( amount ),
		0
	);

	expect(
		order.line_items.map( ( item ) => [
			(
				item.meta_data.find( ( { key } ) => key === '_cwchoice_group' )
					?.value as { path: string }
			 ).path,
			item.variation_id || item.product_id,
			item.quantity,
			minor( item.subtotal as string ),
		] )
	).toEqual( wanted.rows );

	for ( const item of order.line_items ) {
		const amount = minor( item.subtotal as string );
		expect( [
			minor( item.total ),
			minor( item.subtotal_tax as string ),
			minor( item.total_tax ),
		] ).toEqual( [ amount, tax( amount ), tax( amount ) ] );
	}

	expect( [
		minor( order.discount_total ),
		minor( order.shipping_total ),
		minor( order.shipping_tax ),
		minor( order.total_tax ),
		minor( order.total ),
	] ).toEqual( [
		0,
		SHIPPING,
		0,
		lineTax,
		wanted.preCouponSubtotal + lineTax + SHIPPING,
	] );

	const snapshot = JSON.parse(
		order.meta_data.find(
			( { key } ) => key === `_cwchoice_snapshot_${ groupOf( order ) }`
		)?.value as string
	) as {
		groupRevision: number;
		subtotal: number;
		selection: Selection;
		lines: { path: string; amount: number }[];
		answers: { path: string; value: unknown }[];
	};

	expect( snapshot.groupRevision ).toBe( revision );
	expect( snapshot.subtotal ).toBe( wanted.preCouponSubtotal );
	expect( snapshot.selection ).toEqual( { ...input, answers } );
	expect(
		Object.fromEntries(
			snapshot.lines.map( ( { path, amount } ) => [ path, amount ] )
		)
	).toEqual( wanted.lines );
	expect(
		Object.fromEntries(
			snapshot.answers.map( ( { path, value } ) => [ path, value ] )
		)
	).toEqual( answers );
}

/**
 * What is left of the three products whose stock is counted.
 *
 * @param store
 * @param demand Of the vector, by owner of the stock.
 */
async function expectStock(
	store: Store,
	demand: Record< string, number >
): Promise< void > {
	for ( const owner of [ 100, 300, 601 ] ) {
		expect( await store.stock( owner ), `stock of ${ owner }` ).toBe(
			( catalog[ owner ]?.stock ?? 0 ) - ( demand[ owner ] ?? 0 )
		);
	}
}

/**
 * The one order of the store, and the ID of the account "customer", as staff read them.
 *
 * @param browser
 * @param baseURL
 */
async function theOnlyOrder(
	browser: Browser,
	baseURL: string | undefined
): Promise< { order: StoredOrder; account: number | undefined } > {
	const staff = await openStaff( browser, baseURL );
	const orders = await staff.get< StoredOrder[] >( 'orders' );
	const [ account ] = await staff.get< { id: number }[] >(
		'customers?email=customer@shop.test'
	);
	await staff.close();
	expect( orders ).toHaveLength( 1 );
	return { order: orders[ 0 ] as StoredOrder, account: account?.id };
}

async function expectNoOrder(
	browser: Browser,
	baseURL: string | undefined
): Promise< void > {
	const staff = await openStaff( browser, baseURL );
	expect( await staff.get( 'orders' ) ).toEqual( [] );
	expect( await staff.get( 'orders?status=checkout-draft' ) ).toEqual( [] );
	await staff.close();
}

/** What the quote route answers, as far as a refusal needs it. */
type QuoteAnswer = {
	sequence: number;
	issues: { error: string; path: string }[];
};

/**
 * The answers of the quote route from now on. One that the script gave up on is none.
 *
 * @param page
 */
function quoteAnswers( page: Page ): Promise< QuoteAnswer | null >[] {
	const answers: Promise< QuoteAnswer | null >[] = [];
	page.on( 'response', ( response ) => {
		if ( response.url().includes( '/quote' ) ) {
			answers.push( response.json().catch( () => null ) );
		}
	} );
	return answers;
}

/**
 * The answer to the last question for a price names the missing answer of the vector. The script may have it
 * before the button is pressed, or ask for it then.
 *
 * @param entry
 * @param answers Of the quote route.
 */
async function expectRefused(
	entry: Vector,
	answers: Promise< QuoteAnswer | null >[]
): Promise< void > {
	await expect
		.poll( async () => {
			const given = ( await Promise.all( answers ) ).flatMap(
				( answer ) => answer ?? []
			);
			given.sort( ( one, other ) => one.sequence - other.sequence );
			return given.at( -1 )?.issues ?? [];
		} )
		.toMatchObject( [
			{ error: entry.expect.error, path: entry.expect.path },
		] );
}

/**
 * WooCommerce writes its version into the order; it has to be the pinned one of this pair.
 *
 * @param store
 */
function pinnedWooCommerce( store: Store ): string {
	const name = `${ store.pair.toUpperCase() }_WOOCOMMERCE_VERSION`;
	return new RegExp( `^${ name }=(\\S+)`, 'm' ).exec(
		readFileSync( 'tests/env/versions.env', 'utf8' )
	)?.[ 1 ] as string;
}

/** The checkout of the theme of the store comes first. A classic theme can have the Checkout block, too. */
const CHECKOUTS =
	process.env.CWCHOICE_THEME === 'block'
		? ( [ 'block' ] as const )
		: ( [ 'classic', 'block' ] as const );

/** Every flow of a form: C01 and C06 on every checkout, the other vectors on that of the theme. */
const FLOWS = FORMS.flatMap( ( form ) =>
	SHOPPERS.flatMap( ( shopper ) =>
		CHECKOUTS.map( ( checkout, index ) => ( {
			form,
			shopper,
			checkout,
			vectors: index === 0 ? [ 'C01', 'C02', 'C05' ] : [ 'C01' ],
		} ) )
	)
);

for ( const { form, shopper, checkout, vectors } of FLOWS ) {
	const path = `${ form } form to ${ checkout } checkout as ${ shopper }`;

	for ( const id of vectors ) {
		test(
			`${ id } ${ path }`,
			{ tag: id === 'C01' ? '@Q01' : [] },
			async ( { page, store, browser, baseURL } ) => {
				const entry = vector( id );
				const isEdit = id === 'C05';
				await store.useCheckout( checkout );

				if ( shopper === 'customer' ) {
					await logIn( page, 'customer' );
				}

				await choose( page, store, form, entry.input );
				// C05 buys C01 first and then takes the sleeve out.
				await buy(
					page,
					isEdit
						? vector( 'C01' ).expect.preCouponSubtotal
						: entry.expect.preCouponSubtotal
				);

				if ( isEdit ) {
					await editOutSleeve( page, entry.expect.preCouponSubtotal );
				}

				await placeOrder( page, checkout );

				const { order, account } = await theOnlyOrder(
					browser,
					baseURL
				);
				expect( order.customer_id ).toBe(
					shopper === 'guest' ? 0 : account
				);
				expect( order.created_via ).toBe(
					checkout === 'classic' ? 'checkout' : 'store-api'
				);
				expect( order.version ).toBe( pinnedWooCommerce( store ) );
				expectTheVector( order, entry, isEdit ? 2 : 1 );
				await expectStock( store, entry.expect.demand );
				expect( comparable( order ) ).toStrictEqual( record( id ) );
			}
		);
	}

	test(
		`C06 ${ path } is refused`,
		{ tag: '@Q01' },
		async ( { page, store, browser, baseURL } ) => {
			const entry = vector( 'C06' );
			await store.useCheckout( checkout );

			if ( shopper === 'customer' ) {
				await logIn( page, 'customer' );
			}

			// The script asks for the price of what the form holds, and buys only what the answer permits.
			const answers = quoteAnswers( page );
			await choose( page, store, form, entry.input );
			await button( page ).click();

			await expect(
				page.locator( '[data-cwchoice-messages] .cwchoice-errors' )
			).toBeVisible();
			await expect(
				page.locator( `#cwchoice-100-${ entry.expect.path }` )
			).toHaveAttribute( 'aria-invalid', 'true' );
			await expectRefused( entry, answers );
			expect( await groups( page ) ).toEqual( [] );
			expect( await rows( page ) ).toEqual( [] );

			// Nothing to check out, so no checkout and no draft order either.
			await page.goto(
				checkout === 'classic' ? '/classic-checkout/' : '/checkout/'
			);
			await expect(
				page.getByText( /cart is (currently )?empty/i ).first()
			).toBeVisible();
			await expectNoOrder( browser, baseURL );
			await expectStock( store, {} );
		}
	);
}

/*
 * The Store API alone, as a headless shop or an app calls it: the quote, the group operation and the checkout. A
 * shopper who is logged in sends the nonce of WordPress next to the one of the Store API.
 */
for ( const shopper of SHOPPERS ) {
	test(
		`C01 plain Store API as ${ shopper }`,
		{ tag: '@Q01' },
		async ( { page, store, browser, baseURL } ) => {
			const entry = vector( 'C01' );
			await store.publish( 'cable@7' );
			const client = await StoreApi.of( page, shopper );
			const quote = await client.quote( entry.input );
			expect( quote.issues ).toEqual( [] );

			const added = await client.add(
				entry.input,
				quote.quoteFingerprint
			);
			expect( added.status(), await added.text() ).toBe( 200 );
			const placed = await client.checkout();
			expect( placed.status(), await placed.text() ).toBe( 200 );

			const { order, account } = await theOnlyOrder( browser, baseURL );
			expect( order.customer_id ).toBe(
				shopper === 'guest' ? 0 : account
			);
			expect( order.created_via ).toBe( 'store-api' );
			expect( order.version ).toBe( pinnedWooCommerce( store ) );
			expectTheVector( order, entry, 1 );
			await expectStock( store, entry.expect.demand );
			// A script of the shop pages tells where a visitor came from, and there is no page here.
			expect( comparable( order ) ).toStrictEqual(
				withoutAttribution( record( 'C01' ) )
			);
		}
	);

	test(
		`C06 plain Store API as ${ shopper } is refused`,
		{ tag: '@Q01' },
		async ( { page, store, browser, baseURL } ) => {
			const entry = vector( 'C06' );
			await store.publish( 'cable@7' );
			const client = await StoreApi.of( page, shopper );
			// Something that was in the cart before, so that "nothing changed" says something.
			await client.addProduct( 850 );
			const before = await client.cart();

			const quote = await client.quote( entry.input );
			await expectRefused( entry, [ Promise.resolve( quote ) ] );
			const added = await client.add(
				entry.input,
				quote.quoteFingerprint ?? ''
			);
			const error = await added.json();
			expect( added.status(), JSON.stringify( error ) ).toBe( 422 );
			expect( error.code ).toBe( `cwchoice_${ entry.expect.error }` );
			expect( error.data.issues ).toMatchObject( [
				{ error: entry.expect.error, path: entry.expect.path },
			] );

			expect( await client.cart() ).toEqual( before );
			await expectNoOrder( browser, baseURL );
			await expectStock( store, {} );
		}
	);
}

/*
 * The same purchase without a script: the page shows the price, then the form buys at it, then the shortcode checkout
 * takes the order. The Checkout block needs a script, so a block theme uses the shortcode page here too.
 */
test.describe( 'without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test(
		'C01 classic form to classic checkout as guest without JavaScript',
		{ tag: '@Q01' },
		async ( { page, store, browser, baseURL } ) => {
			const entry = vector( 'C01' );
			await store.useCheckout( 'classic' );
			await openCable( page, store, 'classic' );
			// C01 answers every question, so nothing of its record comes from a field that nobody touched.
			const no = page.locator(
				'input[type="hidden"][name="cwchoice[toggles][sleeve]"]'
			);
			await expect( no ).toHaveCount( 0 );
			await chooseCable( page );
			await page.locator( '#pa_finish' ).selectOption( 'black' );
			await button( page ).click();
			await expect( total( page ) ).toHaveText(
				money( entry.expect.preCouponSubtotal )
			);
			// The page has every answer again. It took none out, and the second form says both "no" and "yes" for the sleeve.
			await expect(
				page.locator( '[data-cwchoice-removed] li' )
			).toHaveCount( 0 );
			await expect( no ).toHaveCount( 1 );
			await expect(
				page.locator( '#cwchoice-100-sleeve' )
			).toBeChecked();
			await button( page ).click();
			await expect(
				page.getByText( /added to your cart/i ).first()
			).toBeVisible();
			await placeOrder( page, 'classic' );

			const staff = await openStaff( browser, baseURL );
			const orders = await staff.get< StoredOrder[] >( 'orders' );
			await staff.close();
			expect( orders ).toHaveLength( 1 );
			const [ order ] = orders as [ StoredOrder ];
			expectTheVector( order, entry, 1 );
			await expectStock( store, entry.expect.demand );
			expect( comparable( order ) ).toStrictEqual(
				withoutAttribution( record( 'C01' ) )
			);
		}
	);

	test(
		'C06 classic form as guest without JavaScript is refused',
		{ tag: '@Q01' },
		async ( { page, store, browser, baseURL } ) => {
			const entry = vector( 'C06' );
			await store.useCheckout( 'classic' );
			await openCable( page, store, 'classic' );
			await chooseCable( page );
			await page.locator( '#cwchoice-100-length' ).selectOption( '' );
			await page.locator( '#pa_finish' ).selectOption( 'black' );
			await button( page ).click();

			await expect(
				page.locator( '[data-cwchoice-messages] .cwchoice-errors' )
			).toContainText( 'Length' );
			await expect(
				page.locator( `#cwchoice-100-${ entry.expect.path }` )
			).toHaveAttribute( 'aria-invalid', 'true' );
			expect( await rows( page ) ).toEqual( [] );
			await expectNoOrder( browser, baseURL );
			await expectStock( store, {} );
		}
	);
} );
