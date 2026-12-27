import { expect, type Locator, type Page, test } from '@playwright/test';
import {
	mouse,
	panel,
	saved,
	SCREEN,
	writeCable,
} from '../../tests/e2e/editor-steps';
import { dropdown, dropdownsOf, IMPORT, press } from '../../tests/e2e/imports';
import {
	button,
	chooseFinish,
	logIn,
	placeOrder,
} from '../../tests/e2e/shopper';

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

	const templates = editor.locator( '.cwchoice-empty__cards' );
	await expect( templates.getByRole( 'link' ) ).toHaveCount( 4 );
	await shoot(
		page,
		'first-library',
		editor.getByRole( 'heading', { level: 1 } ),
		editor.locator( '.cwchoice-empty' )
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

test( 'images of the import of dropdowns', async ( { page } ) => {
	await logIn( page, 'manager' );
	await dropdownsOf( page, 800, [
		dropdown( undefined, { required: 1, default: '0' } ),
	] );
	await dropdownsOf( page, 850, [
		dropdown( [
			[ 'No clip', '', 1 ],
			[ 'Demo Clip', '4.00', 1 ],
		] ),
	] );
	const screen = page.locator( '.cwchoice-import' );
	const heading = ( name: string ) => screen.getByRole( 'heading', { name } );

	await page.goto( IMPORT );
	await press( page, 'Right, there are none', 'The answer is saved' );
	await page.goto( IMPORT );
	await shoot(
		page,
		'import-list',
		heading( 'Import dropdowns' ),
		screen.getByRole( 'table' ),
		screen.getByRole( 'button', { name: 'Download everything (JSON)' } )
	);

	await page.goto( `${ IMPORT }&host=850` );
	await page.getByLabel( 'What it is' ).selectOption( 'answer' );
	await page
		.getByRole( 'group', { name: /^Demo Clip/ } )
		.getByLabel( 'SKU, or #ID' )
		.fill( 'DEMO-CLIP' );
	await press( page, 'Save the decisions', 'The decisions are saved.' );
	await page.goto( `${ IMPORT }&host=850` );
	await shoot(
		page,
		'import-options',
		heading( 'Demo Mat' ),
		screen.locator( '.cwchoice-group' ),
		screen.getByRole( 'button', { name: 'Save the decisions' } ).last()
	);

	await press( page, 'Approve', 'is approved' );
	await press(
		page,
		'Prepare the new options',
		'The new options are prepared'
	);
	await page.getByText( 'Show the prices' ).click();
	await shoot(
		page,
		'import-switch',
		heading( 'Prices before and after' ),
		screen.getByRole( 'table' ),
		screen.getByRole( 'button', { name: 'Go live with this product' } )
	);
} );

/**
 * A cable as a shopper configures it: long, with a sleeve, a label and an adapter.
 *
 * @param page
 */
async function addCable( page: Page ): Promise< void > {
	await page.goto( '/product/patch-cable/' );
	const form = page.locator( 'form.cart' );
	await chooseFinish( page, 'classic', 'black' );
	await form.getByLabel( /^Length/ ).selectOption( { index: 2 } );
	await form.getByRole( 'checkbox', { name: /^Sleeve/ } ).check();
	await form.getByRole( 'textbox', { name: 'Label text' } ).fill( 'BENCH' );
	await form
		.getByRole( 'checkbox', { name: /^Right-Angle Adapter/ } )
		.check();
	await form.locator( 'input.qty' ).fill( '2' );
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText( /^\$/ );
	await button( page ).click();
	await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
		'Added to your cart.'
	);
}

/**
 * Somebody else takes over the browser.
 *
 * @param page
 * @param login
 */
async function changeTo( page: Page, login: string ): Promise< void > {
	await page.context().clearCookies();
	await logIn( page, login );
}

/** It buys the cable that the first images publish. */
test( 'images of a purchase and of what follows it', async ( { page } ) => {
	await changeTo( page, 'customer' );
	await addCable( page );

	await page.goto( '/cart/' );
	const cart = page.locator( '.wp-block-woocommerce-cart' );
	// The cable with its answers, and the adapter.
	await expect(
		cart
			.locator( '.wc-block-cart-items__row[data-cart-item-key]' )
			.filter( { visible: true } )
	).toHaveCount( 2 );
	await expect(
		cart.getByRole( 'link', { name: /Edit choices/ } )
	).toBeVisible();
	await shoot( page, 'cart', cart );

	await placeOrder( page, 'classic' );
	const id = /order-received\/(\d+)/.exec( page.url() )?.[ 1 ] ?? '';
	const order = `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }`;

	await changeTo( page, 'manager' );
	await page.goto( order );
	await page
		.getByRole( 'button', { name: 'Refund configured product' } )
		.click();
	const refund = page.getByRole( 'region', {
		name: 'Refund configured product',
	} );
	await refund
		.getByLabel( 'Units to return: Patch Cable - Black' )
		.fill( '1' );
	await refund.getByRole( 'button', { name: 'Preview' } ).click();
	await expect( refund.locator( 'tfoot' ) ).toBeVisible();
	await page.mouse.move( 0, 0 );
	await refund.screenshot( { path: 'test-results/images/refund.png' } );

	await page.getByRole( 'link', { name: 'Pick list' } ).click();
	const sheets = page.locator( '.cwchoice-pick-list' );
	await expect(
		sheets.getByRole( 'heading', { name: /^Build sheet/ } )
	).toBeVisible();
	await shoot( page, 'pick-list', sheets );

	// WooCommerce offers "Order again" for completed orders.
	await page.goto( order );
	await page.locator( '#order_status' ).selectOption( 'wc-completed' );
	await page.locator( 'button.save_order' ).click();
	await expect( page.locator( '#message.updated' ) ).toBeVisible();

	await changeTo( page, 'customer' );
	await page.goto( `/my-account/view-order/${ id }/` );
	await page.getByRole( 'link', { name: 'Order again' } ).click();
	const waiting = page.locator( '.cwchoice-reorder' );
	await expect( waiting ).toBeVisible();
	await shoot( page, 'order-again', waiting );
} );

test( 'image of the settings', async ( { page } ) => {
	await logIn( page, 'manager' );
	await page.goto(
		'/wp-admin/admin.php?page=casoware-custom-choices-settings'
	);
	const screen = page.locator( '#wpbody-content .wrap' );
	await expect(
		screen.getByRole( 'heading', {
			name: 'Before you deactivate the plugin',
		} )
	).toBeVisible();
	await shoot( page, 'settings', screen );
} );

/**
 * Put small drawn pictures into the media library.
 *
 * @param page  Of somebody who may upload.
 * @param nonce
 * @return Their IDs.
 */
async function drawMarks( page: Page, nonce: string ): Promise< number[] > {
	const ids: number[] = [];

	for ( const mark of [ 'circle', 'triangle', 'square' ] ) {
		const picture = await page.evaluate( ( shape ) => {
			const canvas = document.createElement( 'canvas' );
			canvas.width = 300;
			canvas.height = 300;
			const brush = canvas.getContext( '2d' );

			if ( brush ) {
				brush.fillStyle = '#f1f3f4';
				brush.fillRect( 0, 0, 300, 300 );
				brush.fillStyle = '#3d4f5c';
				brush.beginPath();

				if ( shape === 'circle' ) {
					brush.arc( 150, 150, 80, 0, 2 * Math.PI );
				} else if ( shape === 'triangle' ) {
					brush.moveTo( 150, 65 );
					brush.lineTo( 240, 220 );
					brush.lineTo( 60, 220 );
				} else {
					brush.rect( 75, 75, 150, 150 );
				}

				brush.fill();
			}

			return canvas.toDataURL( 'image/png' ).split( ',' )[ 1 ] ?? '';
		}, mark );
		const answer = await page.request.post( '/wp-json/wp/v2/media', {
			headers: {
				'X-WP-Nonce': nonce,
				'Content-Disposition': `attachment; filename="${ mark }.png"`,
				'Content-Type': 'image/png',
			},
			data: Buffer.from( picture, 'base64' ),
		} );
		expect( answer.ok(), await answer.text() ).toBe( true );
		ids.push( ( await answer.json() ).id );
	}

	return ids;
}

/**
 * The cable with more types of fields, stored and published through the routes of the plugin. It runs last,
 * because it changes what the images before show.
 */
test( 'image of a form with more types of fields', async ( { page } ) => {
	await logIn( page, 'manager' );
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
	).text();
	const [ circle, triangle, square ] = await drawMarks( page, nonce );

	const root = '/wp-json/casoware-custom-choices/v1/definitions';
	const call = async (
		method: string,
		route: string,
		data?: Record< string, unknown >
	) => {
		const answer = await page.request.fetch( `${ root }${ route }`, {
			method,
			data,
			headers: { 'X-WP-Nonce': nonce },
		} );
		expect( answer.ok(), await answer.text() ).toBe( true );
		return answer.json();
	};
	const { items } = await call( 'GET', '?status=published' );
	expect( items ).toHaveLength( 1 );
	const stored = await call( 'GET', `/${ items[ 0 ].key }` );
	const document = JSON.parse( stored.document );
	const option = ( id: string, label: string, more: object = {} ) => ( {
		id,
		label,
		outcome: 'base',
		...more,
	} );
	const field = (
		id: string,
		type: string,
		label: string,
		more: object = {}
	) => ( { id, kind: 'field', type, label, required: false, ...more } );
	document.nodes = [
		field( 'color', 'swatch', 'Sheath color', {
			options: [
				option( 'graphite', 'Graphite', { color: '#3d4f5c' } ),
				option( 'red', 'Signal red', { color: '#c0392b' } ),
				option( 'sand', 'Sand', { color: '#d9c7a0' } ),
			],
		} ),
		field( 'band', 'radio', 'Packaging', {
			options: [
				option( 'paper', 'Paper band' ),
				option( 'loose', 'Without packaging' ),
			],
		} ),
		...document.nodes,
		field( 'mark', 'images', 'Mark on the plug', {
			constraints: { maxSelected: 1 },
			options: [
				option( 'circle', 'Circle', { imageId: circle } ),
				option( 'triangle', 'Triangle', { imageId: triangle } ),
				option( 'square', 'Square', { imageId: square } ),
			],
		} ),
		field( 'note', 'textarea', 'Note for the workshop', {
			help: 'For example where the cable runs.',
			constraints: { maxGraphemes: 200 },
		} ),
	];
	const draft = await call( 'PUT', `/${ items[ 0 ].key }`, {
		title: stored.title,
		document: JSON.stringify( document ),
		lockVersion: stored.lockVersion,
	} );
	await call( 'POST', `/${ items[ 0 ].key }/publish`, {
		lockVersion: draft.lockVersion,
		expectedRevision: draft.publishedRevision,
	} );

	await page.context().clearCookies();
	await page.goto( '/product/patch-cable/' );
	const form = page.locator( 'form.cart' );
	await chooseFinish( page, 'classic', 'black' );
	await form.getByLabel( 'Signal red' ).check();
	await form.getByLabel( 'Paper band' ).check();
	await form.getByLabel( /^Length/ ).selectOption( { index: 2 } );
	await form.getByLabel( 'Triangle' ).check();
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText( /^\$/ );
	await shoot( page, 'form-fields', page.locator( '.summary' ) );
} );
