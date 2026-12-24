import type { Locator, Page } from '@playwright/test';
import fixtures from '../fixtures/definitions.json';
import { expect } from './store';

/** The screen for definitions. */
export const SCREEN = '/wp-admin/admin.php?page=casoware-custom-choices';

/** Two ways to do the same: with the mouse, or without it. */
export interface Hands {
	press: ( target: Locator ) => Promise< void >;
	type: ( target: Locator, text: string ) => Promise< void >;
	choose: ( target: Locator, label: string ) => Promise< void >;
}

export const mouse: Hands = {
	press: ( target ) => target.click(),
	type: ( target, text ) => target.fill( text ),
	choose: async ( target, label ) => {
		await target.selectOption( { label } );
	},
};

/** So many stops are more than the whole screen has. */
const MOST_STOPS = 250;

/**
 * Only keys: whatever is not reachable with them makes the test fail.
 *
 * @param page
 */
export function keyboard( page: Page ): Hands {
	const reach = async ( target: Locator ) => {
		await expect( target ).toBeVisible();
		await expect( target ).toBeEnabled();

		for ( let stop = 0; stop < MOST_STOPS; stop++ ) {
			if (
				await target.evaluate(
					( element ) =>
						element === element.ownerDocument.activeElement
				)
			) {
				return;
			}

			await page.keyboard.press( 'Tab' );
		}

		throw new Error( `Not reachable with the keyboard: ${ target }` );
	};

	return {
		press: async ( target ) => {
			await reach( target );
			const isCheckbox =
				( await target.getAttribute( 'type' ) ) === 'checkbox';
			await page.keyboard.press( isCheckbox ? 'Space' : 'Enter' );
		},
		type: async ( target, text ) => {
			await reach( target );
			await page.keyboard.press( 'ControlOrMeta+a' );
			await page.keyboard.type( text );
		},
		choose: async ( target, label ) => {
			await reach( target );
			await page.keyboard.type( label );
			await expect( target.locator( 'option:checked' ) ).toHaveText(
				label
			);
		},
	};
}

/**
 * Look up something in the open dialog and wait for the answer. The rows of the search before stay until then.
 *
 * @param page
 * @param hands
 * @param text
 */
export async function lookUp(
	page: Page,
	hands: Hands,
	text: string
): Promise< void > {
	const dialog = page.getByRole( 'dialog' );
	await hands.type( dialog.getByRole( 'searchbox' ), text );
	await expect( dialog.locator( '[aria-busy="true"]' ) ).toHaveCount( 0 );
}

/**
 * The row of a product in the open dialog, with its variations once they are open.
 *
 * @param page
 * @param text That only this product shows, as a whole: its name or SKU.
 */
export const resultOf = ( page: Page, text: string ): Locator =>
	page
		.getByRole( 'dialog' )
		.locator( '.cwchoice-picker__results > li' )
		.filter( { has: page.getByText( text, { exact: true } ) } );

/**
 * Look up a product in the open dialog and take it.
 *
 * @param page
 * @param hands
 * @param sku
 */
export async function pick(
	page: Page,
	hands: Hands,
	sku: string
): Promise< void > {
	await lookUp( page, hands, sku );
	// The first button of a row is the product itself.
	await hands.press( resultOf( page, sku ).getByRole( 'button' ).first() );
}

async function addNode(
	page: Page,
	hands: Hands,
	type: string,
	label: string
): Promise< void > {
	await hands.press( page.getByRole( 'button', { name: 'Add a choice' } ) );
	const item = page.getByRole( 'menuitem', { name: type, exact: true } );

	if ( hands === mouse ) {
		await item.click();
	} else {
		// A menu is one stop, and its items are reached with the arrows.
		await expect( item ).toBeVisible();

		while (
			! ( await item.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			) )
		) {
			await page.keyboard.press( 'ArrowDown' );
		}

		await page.keyboard.press( 'Enter' );
	}

	const field = panel( page ).getByLabel( 'Label', { exact: true } ).first();
	// Whoever adds something names it next.
	await expect( field ).toBeFocused();
	await page.keyboard.type( label );
}

export const panel = ( page: Page ) => page.locator( '.cwchoice-editor__main' );

export const saved = ( page: Page ) =>
	expect( page.locator( '.cwchoice-save' ) ).toHaveText( 'Saved' );

/**
 * Write the definition `cable` of the fixtures by hand, from the empty library on.
 *
 * @param page
 * @param hands
 */
export async function writeCable( page: Page, hands: Hands ): Promise< void > {
	const main = panel( page );
	await page.goto( SCREEN );
	await hands.press( page.getByRole( 'link', { name: /^Fields/ } ) );
	await hands.type( page.getByLabel( 'Title for staff' ), 'Cable' );

	// Where it applies.
	await hands.press(
		main
			.getByRole( 'region', { name: 'For these products' } )
			.getByRole( 'button', { name: 'Product', exact: true } )
	);
	await pick( page, hands, 'CAB' );
	await expect( main.getByText( /^Product: / ) ).toBeVisible();

	// Length: the standard one is part of the cable, the long one is a service with a price.
	await addNode( page, hands, 'Dropdown', 'Length' );
	await hands.press( main.getByLabel( 'Required' ) );
	const options = main
		.getByRole( 'region', { name: 'Options' } )
		.locator( '.cwchoice-option' );
	const label = ( option: Locator ) =>
		option.getByLabel( 'Label', { exact: true } );
	await hands.type( label( options.nth( 0 ) ), 'Standard' );
	await hands.choose(
		options.nth( 0 ).getByLabel( 'Effect' ),
		'Included in base'
	);
	await hands.type(
		options.nth( 0 ).getByLabel( 'Note for production' ),
		'Standard length'
	);

	if ( ( await options.count() ) < 2 ) {
		await hands.press(
			main.getByRole( 'button', { name: 'Add an option' } )
		);
	}

	await hands.type( label( options.nth( 1 ) ), 'Long' );
	await hands.choose(
		options.nth( 1 ).getByLabel( 'Effect' ),
		'Adds products'
	);
	await hands.press(
		options.nth( 1 ).getByRole( 'button', { name: 'Use existing product' } )
	);
	await pick( page, hands, 'LEN-LONG' );
	await hands.choose(
		options.nth( 1 ).getByLabel( 'Supply' ),
		'Service, nothing to ship'
	);

	// Sleeve: yes or no.
	await addNode( page, hands, 'Yes or no', 'Sleeve' );
	await hands.press(
		main.getByRole( 'button', { name: 'Use existing product' } )
	);
	await pick( page, hands, 'SLEEVE-BLK' );
	await hands.choose(
		main.getByLabel( 'Supply', { exact: true } ),
		'Installed in the product'
	);

	// A text to print, set up once for all cables of the purchase.
	await addNode( page, hands, 'Text', 'Label text' );
	await hands.press(
		main.getByRole( 'button', { name: 'Use existing product' } )
	);
	await pick( page, hands, 'LABEL-SET' );
	await hands.choose( main.getByLabel( 'Counted' ), 'once per purchase' );
	await hands.choose(
		main.getByLabel( 'Supply', { exact: true } ),
		'Service, nothing to ship'
	);
	await hands.type( main.getByLabel( 'Most characters' ), '12' );

	// An adapter at 90%, with 5% off the cable.
	await addNode( page, hands, 'Products', 'Add an adapter' );
	await hands.press( main.getByRole( 'button', { name: 'Add products' } ) );
	await pick( page, hands, 'ADAPTER' );
	await expect( page.getByText( /^Added: / ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await expect( page.getByRole( 'dialog' ) ).toBeHidden();
	await hands.type( main.getByLabel( 'Most units' ), '2' );
	await hands.choose( main.getByLabel( 'Counted' ), 'once per purchase' );
	await hands.choose(
		main.getByLabel( 'Price', { exact: true } ),
		'Percent of its price'
	);
	await hands.type( main.getByLabel( 'Percent', { exact: true } ), '90' );
	// An accessory follows a sale from the start.
	await expect(
		main.getByLabel( 'Never above its current price' )
	).toBeChecked();
	await hands.choose(
		main.getByLabel( 'Discount on the main product' ),
		'Percent off'
	);
	await hands.type(
		main.getByLabel( 'Percent', { exact: true } ).last(),
		'5'
	);
	await hands.choose(
		main.getByLabel( 'Supply', { exact: true } ),
		'Supplied separately'
	);
	await saved( page );
}

type Data = Record< string, unknown >;

export interface Stored {
	key: string;
	title: string;
	status: string;
	document: string;
	lockVersion: number;
	publishedRevision: number | null;
}

/**
 * Ask the REST API as the person on the page.
 *
 * @param page
 * @param path
 * @param data For a POST.
 */
export const api = < T = Stored >(
	page: Page,
	path: string,
	data?: object
): Promise< T > =>
	page.evaluate(
		( options ) =>
			(
				window as unknown as {
					wp: { apiFetch: ( options: object ) => Promise< T > };
				}
			 ).wp.apiFetch( options ),
		{
			path: `/casoware-custom-choices/v1/definitions${ path }`,
			...( data ? { method: 'POST', data } : {} ),
		}
	);

/**
 * The definition that is open on the page, as the server has it.
 *
 * @param page
 */
export const opened = ( page: Page ): Promise< Stored > =>
	api( page, `/${ new URL( page.url() ).searchParams.get( 'definition' ) }` );

/**
 * The IDs that somebody or something has made up, in the order of the document.
 * @param value
 */
function idsOf( value: unknown ): string[] {
	if ( Array.isArray( value ) ) {
		return value.flatMap( idsOf );
	}

	if ( typeof value !== 'object' || value === null ) {
		return [];
	}

	const { id, role, ...others } = value as Data;
	return [
		...[ id, role ].filter( ( one ) => typeof one === 'string' ),
		// The same parts in the same order, however the properties are sorted.
		...Object.keys( others )
			.sort()
			.flatMap( ( key ) => idsOf( others[ key ] ) ),
	];
}

/**
 * Expect a document to be the definition `cable`, apart from the IDs and the number of the revision.
 *
 * @param text JSON.
 */
export function expectCable( text: string ): void {
	const cable = fixtures.definitions[ 'cable@7' ];
	const document = JSON.parse( text );
	const expected = idsOf( cable );
	const actual = idsOf( document );
	expect( actual ).toHaveLength( expected.length );
	expect( new Set( actual ).size ).toBe( actual.length );

	for ( const id of actual ) {
		expect( id ).toMatch( /^[dnorb]_[0-9a-z]{12}$/ );
	}

	const names = new Map(
		actual.map( ( id, index ) => [ id, expected[ index ] ] )
	);
	const renamed = JSON.parse( text, ( _, value ) =>
		typeof value === 'string' ? ( names.get( value ) ?? value ) : value
	);
	expect( { ...renamed, revision: cable.revision } ).toStrictEqual( cable );
}
