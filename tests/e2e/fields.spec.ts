import AxeBuilder from '@axe-core/playwright';
import type { Browser, Page } from '@playwright/test';
import {
	answerEverything,
	control,
	everyType,
	expectEverything,
	STEEL_RULES,
	uploadImage,
} from './every-type';
import {
	button,
	chooseFinish,
	FORMS,
	groups,
	placeOrder,
	rows,
	type FormKind,
} from './shopper';
import { expect, test, type Store } from './store';

/** What the order has for the host, for what the answers add in the order of the form, and for the accessory. */
const LINES = [ '4000', '900', '1000', '300', '123450', '1800' ];
/** The same in the cart, where the host has the price of what the answers add. */
const ROWS = [ '129650', '0', '0', '0', '0', '1800' ];
const TOTAL = '$1,314.50';
const REASON = 'Steel cannot be printed or engraved.';

const total = ( page: Page ) => page.locator( '[data-cwchoice-total]' );
const removed = ( page: Page ) => page.locator( '[data-cwchoice-removed]' );
const status = ( page: Page ) => page.locator( '[data-cwchoice-status]' );
const errors = ( page: Page ) =>
	page.locator( '[data-cwchoice-messages] .cwchoice-errors' );

async function open(
	{ page, store, browser }: { page: Page; store: Store; browser: Browser },
	form: FormKind
): Promise< void > {
	const manager = await browser.newContext( {
		baseURL: 'http://shop.test',
		javaScriptEnabled: true,
	} );
	const imageId = await uploadImage( await manager.newPage() );
	await manager.close();
	await store.useProductPage( form );
	await store.publishNodes( 'cable@7', everyType( imageId ), STEEL_RULES );
	await page.goto( '/product/cab/' );
}

/**
 * Barriers in the choices. The rest of the page is the theme's.
 *
 * @param page
 */
async function barriers( page: Page ): Promise< string[] > {
	const { violations } = await new AxeBuilder( { page } )
		.include( '[data-cwchoice-configurator]' )
		.analyze();
	return violations
		.filter( ( { impact } ) =>
			[ 'serious', 'critical' ].includes( impact ?? '' )
		)
		.map(
			( { id, nodes } ) =>
				`${ id }: ${ nodes.map( ( { html } ) => html ).join( ' ' ) }`
		);
}

/**
 * For people to look at.
 *
 * @param page
 * @param name
 */
const picture = ( page: Page, name: string ) =>
	page.screenshot( {
		path: `test-results/screens/${ process.env.CWCHOICE_THEME }-${ name }.png`,
		fullPage: true,
	} );

for ( const form of FORMS ) {
	test( `the ${ form } form sells an answer of every type`, async ( {
		page,
		store,
		browser,
	} ) => {
		await open( { page, store, browser }, form );
		await answerEverything( page );
		await chooseFinish( page, form, 'black' );
		await expect( total( page ) ).toHaveText( TOTAL );
		await picture( page, `${ form }-1280` );
		await button( page ).click();
		await expect( status( page ) ).toContainText( 'Added to your cart.' );
		expect( await rows( page ) ).toEqual( ROWS );

		const [ group ] = await groups( page );
		await page.goto( `/product/cab/?cwchoice_edit=${ group?.id }` );
		await expectEverything( page );

		await placeOrder( page, 'classic' );
		expect( await store.orders() ).toMatchObject( [
			{ lines: LINES.map( ( row ) => ( { subtotal: decimal( row ) } ) ) },
		] );
	} );

	test( `the ${ form } form takes back what another answer rules out`, async ( {
		page,
		store,
		browser,
	} ) => {
		await open( { page, store, browser }, form );
		await answerEverything( page );
		await control( page, 'offer' ).getByRole( 'checkbox' ).nth( 1 ).check();
		await chooseFinish( page, form, 'black' );
		await expect( total( page ) ).toHaveText( '$1,321.50' );
		await page.evaluate( () => {
			const live = document.querySelector( '[data-cwchoice-live]' );
			const said: string[] = [];
			Object.assign( window, { said } );
			new MutationObserver( () =>
				said.push( live?.textContent ?? '' )
			).observe( live as Node, { childList: true } );
		} );

		// At the lower edge of the screen, where the text below it would be out of sight.
		const steel = control( page, 'material' ).getByLabel( 'Steel braid' );
		await steel.evaluate( ( input ) =>
			input.scrollIntoView( { block: 'end' } )
		);
		await steel.focus();
		await page.keyboard.press( 'Space' );
		await expect( removed( page ).getByRole( 'listitem' ) ).toHaveText( [
			`Motifs: ${ REASON }`,
			`Extras – Gloss finish: ${ REASON }`,
			`Engraving: ${ REASON }`,
			/^Accessories – .*: The clip does not hold steel\.$/,
		] );
		await expect( total( page ) ).toHaveText( TOTAL );
		await expect( control( page, 'engraving' ) ).toHaveCount( 0 );
		await expect(
			control( page, 'motifs' ).locator( 'input:checked' )
		).toHaveCount( 0 );
		await expect( control( page, 'motifs' ) ).toContainText( REASON );
		await expect(
			control( page, 'extras' ).getByLabel( 'Gloss finish' )
		).toBeDisabled();
		// What no rule names stays, with the focus where it was.
		await expect(
			control( page, 'email' ).getByRole( 'textbox' )
		).toHaveAttribute( 'aria-required', 'true' );
		await expect(
			control( page, 'email' ).getByRole( 'textbox' )
		).toHaveValue( 'alex@shop.test' );
		await expect(
			control( page, 'material' ).getByLabel( 'Steel braid' )
		).toBeFocused();
		// The page did not jump, and the text is where the shopper looks.
		await expect( removed( page ) ).toBeInViewport( { ratio: 1 } );
		expect( await barriers( page ) ).toEqual( [] );
		await picture( page, `${ form }-removed` );

		const said = () =>
			page.evaluate( () =>
				( window as unknown as { said: string[] } ).said.filter(
					( text ) => text.includes( 'removed' )
				)
			);
		await expect.poll( said ).toHaveLength( 1 );
		expect( ( await said() )[ 0 ] ).toContain( `Engraving: ${ REASON }` );

		// Nothing comes back by itself, and the explanation goes with the next change.
		await control( page, 'material' )
			.getByRole( 'radio', { name: /^Cotton \+/ } )
			.check();
		await expect( removed( page ).getByRole( 'listitem' ) ).toHaveCount(
			0
		);
		await expect(
			control( page, 'engraving' ).getByRole( 'textbox' )
		).toHaveValue( '' );
		await expect(
			control( page, 'motifs' ).locator( 'input:checked' )
		).toHaveCount( 0 );
		await page.waitForTimeout( 1500 );
		expect( await said() ).toHaveLength( 1 );
	} );

	test( `the ${ form } form has no barriers and fits a small screen`, async ( {
		page,
		store,
		browser,
	} ) => {
		await open( { page, store, browser }, form );
		expect( await barriers( page ) ).toEqual( [] );

		// Steel, a shade without a color, and answers that are wrong or missing.
		await control( page, 'material' ).getByLabel( 'Steel braid' ).check();
		await control( page, 'width' ).getByRole( 'textbox' ).fill( 'wide' );
		await control( page, 'site' ).getByRole( 'textbox' ).fill( 'logo' );
		await control( page, 'extras' )
			.getByRole( 'checkbox', { name: /^Spare shade/ } )
			.check();
		await chooseFinish( page, form, 'black' );
		await button( page ).click();
		await expect( errors( page ) ).toBeVisible();
		await expect(
			control( page, 'width' ).getByRole( 'textbox' )
		).toHaveValue( 'wide' );
		await expect(
			control( page, 'width' ).getByRole( 'textbox' )
		).toHaveAccessibleDescription(
			/0\.5 to 2000.*Measured at the plug\..*not allowed/
		);
		await expect( control( page, 'material' ) ).toHaveAccessibleDescription(
			''
		);
		expect( await barriers( page ) ).toEqual( [] );
		await picture( page, `${ form }-errors-1280` );

		await page.setViewportSize( { width: 320, height: 640 } );
		expect(
			await page.evaluate( () => {
				const right = document.documentElement.clientWidth;
				return [
					...document.querySelectorAll(
						'[data-cwchoice-configurator], [data-cwchoice-configurator] *'
					),
				]
					.filter(
						( { classList } ) =>
							! classList.contains( 'screen-reader-text' )
					)
					.filter(
						( element ) =>
							element.getBoundingClientRect().right > right + 0.5
					)
					.map( ( { outerHTML } ) => outerHTML.slice( 0, 200 ) );
			} )
		).toEqual( [] );
		expect(
			await page.evaluate( () => document.documentElement.scrollWidth )
		).toBeLessThanOrEqual( 320 );
		expect( await barriers( page ) ).toEqual( [] );
		await picture( page, `${ form }-errors-320` );
	} );
}

test( 'the choices can be made with the keyboard alone', async ( {
	page,
	store,
	browser,
} ) => {
	await open( { page, store, browser }, 'classic' );
	const focused = page.locator( ':focus' );
	const press = async ( ...keys: string[] ) => {
		for ( const key of keys ) {
			await page.keyboard.press( key );
		}
	};

	await control( page, 'labels' ).getByRole( 'textbox' ).focus();
	await page.keyboard.type( '3' );
	await press( 'Tab', 'Tab', 'Space', 'ArrowDown', 'ArrowDown' );
	await expect( focused ).toHaveAttribute( 'value', 'shaded' );

	// The color of the shade opens at once and is next.
	await press( 'Tab' );
	await expect( focused ).toHaveAccessibleName( /color/i );
	await focused.selectOption( 'blue' );
	await press( 'Tab' );
	await expect( focused ).toHaveAccessibleName( 'No choice' );
	await press( 'ArrowDown', 'ArrowDown' );
	await expect( focused ).toHaveAccessibleName( 'White' );
	await expect( focused ).toBeChecked();
	await press( 'Tab', 'Space', 'Tab', 'Space', 'Tab' );
	await expect( focused ).toHaveAccessibleName( 'Moon' );
	await press( 'Tab', 'Space' );
	await expect( focused ).toHaveAccessibleName( /^Spare shade/ );
	await press( 'Tab' );
	await focused.selectOption( 'red' );

	await expect( control( page, 'tint' ) ).toHaveRole( 'radiogroup' );
	await expect( control( page, 'motifs' ) ).toHaveRole( 'group' );
	await expect(
		control( page, 'motifs' ).locator( 'input:checked' )
	).toHaveCount( 2 );
	await control( page, 'length' )
		.getByLabel( 'Length' )
		.selectOption( 'standard' );
	await chooseFinish( page, 'classic', 'black' );
	// 40.00, three label sets of 5.00 and two shades of 12.00.
	await expect( total( page ) ).toHaveText( '$79.00' );
} );

test( 'numbers are written and read as the shop writes its prices', async ( {
	page,
	store,
	browser,
} ) => {
	await store.setOptions( {
		woocommerce_price_decimal_sep: ',',
		woocommerce_price_thousand_sep: '.',
		woocommerce_currency: 'EUR',
		woocommerce_currency_pos: 'right_space',
	} );
	await open( { page, store, browser }, 'classic' );
	await expect( control( page, 'width' ) ).toContainText( '0,5 to 2000' );
	await answerEverything( page, '1.012,75', '1.234,50' );
	await chooseFinish( page, 'classic', 'black' );
	await expect( total( page ) ).toHaveText( '1.314,50 €' );
	await picture( page, 'comma-1280' );
	await button( page ).click();
	await expect( status( page ) ).toContainText( 'Added to your cart.' );
	expect( await rows( page ) ).toEqual( ROWS );

	const [ group ] = await groups( page );
	await page.goto( `/product/cab/?cwchoice_edit=${ group?.id }` );
	await expectEverything( page, '1012,75', '1234,50' );
	await expect( total( page ) ).toHaveText( '1.314,50 €' );
} );

test.describe( 'without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	for ( const [ name, separators, texts ] of [
		[ 'a point', [ '.', ',' ], [ '12.75', '1,234.50', '1234.50' ] ],
		[ 'a comma', [ ',', '.' ], [ '12,75', '1.234,50', '1234,50' ] ],
	] as const ) {
		test( `an answer of every type is bought in a shop with ${ name }`, async ( {
			page,
			store,
			browser,
		} ) => {
			await store.setOptions( {
				woocommerce_price_decimal_sep: separators[ 0 ],
				woocommerce_price_thousand_sep: separators[ 1 ],
			} );
			await open( { page, store, browser }, 'classic' );
			const [ width, donation, again ] = texts;
			await answerEverything( page, width, donation );
			await page.locator( '#pa_finish' ).selectOption( 'black' );
			await button( page ).click();

			await expect( total( page ) ).toBeVisible();
			await expectEverything( page, width, again );
			expect( await rows( page ) ).toEqual( [] );

			await button( page ).click();
			await expect(
				page.getByText( /added to your cart/i ).first()
			).toBeVisible();
			expect( await rows( page ) ).toEqual( ROWS );
		} );
	}

	test( 'answers that another one rules out are named before the price', async ( {
		page,
		store,
		browser,
	} ) => {
		await open( { page, store, browser }, 'classic' );
		await answerEverything( page );
		await control( page, 'material' ).getByLabel( 'Steel braid' ).check();
		await page.locator( '#pa_finish' ).selectOption( 'black' );
		await button( page ).click();

		await expect( errors( page ) ).toBeVisible();
		await expect( removed( page ).getByRole( 'listitem' ) ).toHaveText( [
			`Motifs: ${ REASON }`,
			`Extras – Gloss finish: ${ REASON }`,
			`Engraving: ${ REASON }`,
		] );
		await expect( total( page ) ).toBeHidden();
		await expect( control( page, 'engraving' ) ).toHaveCount( 0 );
		await picture( page, 'removed-without-script' );

		await button( page ).click();
		await expect( total( page ) ).toHaveText( TOTAL );
		await expect( removed( page ).getByRole( 'listitem' ) ).toHaveCount(
			0
		);
		expect( await rows( page ) ).toEqual( [] );

		await button( page ).click();
		expect( await rows( page ) ).toEqual( ROWS );
	} );
} );

function decimal( minor: string ): string {
	return `${ minor.slice( 0, -2 ) }.${ minor.slice( -2 ) }`;
}
