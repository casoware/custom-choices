import { expect, type Locator, type Page, test } from '@playwright/test';
import {
	mouse,
	panel,
	pick,
	saved,
	SCREEN,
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

/**
 * Write the definition of the desk lamp, from the empty library on.
 *
 * @param page
 */
async function writeLamp( page: Page ): Promise< void > {
	const main = panel( page );
	const click = ( name: string ) =>
		main.getByRole( 'button', { name, exact: true } ).click();
	const add = async ( type: string, label: string ) => {
		await page.getByRole( 'button', { name: 'Add a choice' } ).click();
		await page.getByRole( 'menuitem', { name: type, exact: true } ).click();
		const field = main.getByLabel( 'Label', { exact: true } ).first();
		// Whoever adds something names it next.
		await expect( field ).toBeFocused();
		await field.fill( label );
	};
	const supply = ( how: string ) =>
		main
			.getByLabel( 'Supply', { exact: true } )
			.selectOption( { label: how } );

	await page.goto( SCREEN );
	await page.getByRole( 'link', { name: /^Fields/ } ).click();
	await page.getByLabel( 'Title for staff' ).fill( 'Lamp' );
	await main
		.getByRole( 'region', { name: 'For these products' } )
		.getByRole( 'button', { name: 'Product', exact: true } )
		.click();
	await pick( page, mouse, 'LAMP' );
	await expect( main.getByText( /^Product: / ) ).toBeVisible();

	await add( 'Dropdown', 'Arm' );
	await main.getByLabel( 'Required' ).check();
	const options = main
		.getByRole( 'region', { name: 'Options' } )
		.locator( '.cwchoice-option' );

	if ( ( await options.count() ) < 2 ) {
		await click( 'Add an option' );
	}

	const [ standard, long ] = [ options.nth( 0 ), options.nth( 1 ) ];
	await standard.getByLabel( 'Label', { exact: true } ).fill( 'Standard' );
	await standard
		.getByLabel( 'Effect' )
		.selectOption( { label: 'Included in base' } );
	await long.getByLabel( 'Label', { exact: true } ).fill( 'Long' );
	await long
		.getByLabel( 'Effect' )
		.selectOption( { label: 'Adds products' } );
	await click( 'Use existing product' );
	await pick( page, mouse, 'ARM-LONG' );
	await supply( 'Installed in the product' );

	await add( 'Yes or no', 'Dimmer' );
	await click( 'Use existing product' );
	await pick( page, mouse, 'DIMMER' );
	await supply( 'Installed in the product' );

	await add( 'Text', 'Engraving' );
	await click( 'Use existing product' );
	await pick( page, mouse, 'ENGRAVING' );
	await main
		.getByLabel( 'Counted' )
		.selectOption( { label: 'once per purchase' } );
	await supply( 'Service, nothing to ship' );
	await main.getByLabel( 'Most characters' ).fill( '12' );

	// A bulb at 90%, with 5% off the lamp.
	await add( 'Products', 'Add a bulb' );
	await click( 'Add products' );
	await pick( page, mouse, 'BULB' );
	await expect( page.getByText( /^Added: / ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await expect( page.getByRole( 'dialog' ) ).toBeHidden();
	await main.getByLabel( 'Most units' ).fill( '2' );
	await main
		.getByLabel( 'Counted' )
		.selectOption( { label: 'once per purchase' } );
	await main
		.getByLabel( 'Price', { exact: true } )
		.selectOption( { label: 'Percent of its price' } );
	await main.getByLabel( 'Percent', { exact: true } ).fill( '90' );
	await main
		.getByLabel( 'Discount on the main product' )
		.selectOption( { label: 'Percent off' } );
	await main.getByLabel( 'Percent', { exact: true } ).last().fill( '5' );
	await supply( 'Supplied separately' );
	await saved( page );
}

/**
 * Configure the lamp on its page as a shopper does: black, with a long arm, a dimmer, an engraving and a bulb.
 *
 * @param page
 */
async function fillLamp( page: Page ): Promise< Locator > {
	await page.goto( '/product/desk-lamp/' );
	const form = page.locator( 'form.cart' );
	await chooseFinish( page, 'classic', 'black' );
	await form.getByLabel( /^Arm/ ).selectOption( { index: 2 } );
	await form.getByRole( 'checkbox', { name: /^Dimmer/ } ).check();
	await form.getByRole( 'textbox', { name: 'Engraving' } ).fill( 'FOR ALEX' );
	await form.getByRole( 'checkbox', { name: /^LED Bulb/ } ).check();
	return form;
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

	await writeLamp( page );
	await open( 'Where it applies' );
	await shoot(
		page,
		'first-targets',
		editor.getByLabel( 'Title for staff' ),
		outline,
		main
	);
	await open( 'Arm' );
	await shoot( page, 'first-options', outline, main );
	await open( 'Add a bulb' );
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
		.selectOption( { label: 'Dimmer' } );
	await main
		.getByLabel( 'Reason that the shopper reads' )
		.fill( 'Only the long arm has room for a dimmer.' );
	await saved( page );
	await shoot( page, 'first-rule', main );

	const black = preview.getByRole( 'option', {
		name: 'Desk Lamp - Black',
	} );
	await preview
		.getByLabel( /^Variation/ )
		.selectOption( ( await black.getAttribute( 'value' ) ) ?? '' );
	await preview
		.getByLabel( /^Arm/ )
		.selectOption( { label: 'Long + $9.00' } );
	await preview.getByRole( 'checkbox', { name: /^Dimmer/ } ).check();
	await preview.getByLabel( /^Engraving/ ).fill( 'FOR ALEX' );
	await preview.getByLabel( /^Add a bulb/ ).selectOption( { index: 1 } );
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
	const form = await fillLamp( page );
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$71.20'
	);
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

	await box.getByRole( 'link', { name: 'Lamp', exact: true } ).click();
	await page
		.getByRole( 'navigation', { name: 'Parts of the definition' } )
		.getByRole( 'button', { name: 'Add a bulb' } )
		.click();
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	await dialog.getByRole( 'searchbox' ).fill( 'Linen Shade' );
	await dialog.getByRole( 'button', { name: 'Create a product…' } ).click();
	await dialog.getByLabel( 'SKU' ).fill( 'SHADE-LINEN' );
	await dialog.getByLabel( 'Price' ).fill( '14.50' );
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
 * Put two of the lamp into the cart.
 *
 * @param page
 */
async function addLamps( page: Page ): Promise< void > {
	const form = await fillLamp( page );
	await form.locator( 'input.qty' ).fill( '2' );
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$130.20'
	);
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

/** It buys the lamp that the first images publish. */
test( 'images of a purchase and of what follows it', async ( { page } ) => {
	await changeTo( page, 'customer' );
	await addLamps( page );

	await page.goto( '/cart/' );
	const cart = page.locator( '.wp-block-woocommerce-cart' );
	// The lamp with its answers, and the bulb.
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
	await refund.getByLabel( 'Units to return: Desk Lamp - Black' ).fill( '1' );
	await refund.getByRole( 'button', { name: 'Preview' } ).click();
	await expect( refund.locator( 'tfoot' ) ).toBeVisible();
	await page.mouse.move( 0, 0 );
	await refund.screenshot( { path: 'test-results/images/refund.png' } );
	// The open panel is in place of the buttons below the items.
	await refund.getByRole( 'button', { name: 'Back' } ).click();
	await refund.getByRole( 'button', { name: 'Cancel' } ).click();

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

/** A mug with more types of fields, stored and published through the routes of the plugin. */
test( 'image of a form with more types of fields', async ( { page } ) => {
	await logIn( page, 'manager' );
	const nonce = await (
		await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
	).text();
	const [ circle, triangle, square ] = await drawMarks( page, nonce );

	const call = async (
		method: string,
		route: string,
		data?: Record< string, unknown >
	) => {
		const answer = await page.request.fetch(
			`/wp-json/casoware-custom-choices/v1/${ route }`,
			{ method, data, headers: { 'X-WP-Nonce': nonce } }
		);
		expect( answer.ok(), await answer.text() ).toBe( true );
		return answer.json();
	};
	const idOf = async ( sku: string ): Promise< number > => {
		const { items } = await call(
			'GET',
			`products/search?search=${ sku }`
		);
		return items.find( ( item: { sku: string } ) => item.sku === sku ).id;
	};
	const adds = async ( sku: string, more: object = {} ) => ( {
		bindings: [
			{
				role: sku.toLowerCase(),
				productId: await idOf( sku ),
				units: { per: 'host', count: 1 },
				price: { mode: 'catalog' },
				fulfillment: 'installed',
				...more,
			},
		],
	} );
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
	const nodes = [
		field( 'glaze', 'swatch', 'Glaze', {
			options: [
				option( 'graphite', 'Graphite', { color: '#3d4f5c' } ),
				option( 'red', 'Brick red', { color: '#c0392b' } ),
				option( 'sand', 'Sand', { color: '#d9c7a0' } ),
			],
		} ),
		field( 'packaging', 'radio', 'Packaging', {
			options: [
				option( 'paper', 'Paper wrap' ),
				option( 'loose', 'Without packaging' ),
			],
		} ),
		field( 'handle', 'select', 'Handle', {
			required: true,
			options: [
				option( 'ceramic', 'Ceramic' ),
				option( 'bamboo', 'Bamboo', {
					outcome: 'bindings',
					...( await adds( 'HANDLE' ) ),
				} ),
			],
		} ),
		field( 'lid', 'toggle', 'Lid', await adds( 'LID' ) ),
		field( 'engraving', 'text', 'Engraving', {
			constraints: { maxGraphemes: 12 },
			...( await adds( 'ENGRAVING', {
				units: { per: 'group', count: 1 },
				fulfillment: 'virtual',
			} ) ),
		} ),
		{
			id: 'coaster',
			kind: 'slot',
			label: 'Add a coaster',
			required: false,
			source: { products: [ { productId: await idOf( 'COASTER' ) } ] },
			select: { min: 0, max: 1 },
			units: { per: 'group', min: 1, max: 4, step: 1, default: 1 },
			price: {
				mode: 'percentPayable',
				basis: 'active',
				bps: 9000,
				saleCap: true,
			},
			link: 'linked',
			fulfillment: 'loose',
		},
		field( 'symbol', 'images', 'Symbol', {
			constraints: { maxSelected: 1 },
			options: [
				option( 'circle', 'Circle', { imageId: circle } ),
				option( 'triangle', 'Triangle', { imageId: triangle } ),
				option( 'square', 'Square', { imageId: square } ),
			],
		} ),
		field( 'message', 'textarea', 'Message for the gift card', {
			help: 'We write it by hand.',
			constraints: { maxGraphemes: 200 },
		} ),
	];
	const { key, lockVersion } = await call( 'POST', 'definitions', {
		title: 'Mug',
		document: JSON.stringify( {
			schemaVersion: 1,
			id: 'mug',
			revision: 1,
			preset: 'fields',
			targets: {
				include: [ { productId: await idOf( 'MUG' ) } ],
				exclude: [],
			},
			nodes,
			rules: [],
		} ),
	} );
	await call( 'POST', `definitions/${ key }/publish`, {
		lockVersion,
		expectedRevision: null,
	} );

	await page.context().clearCookies();
	await page.goto( '/product/ceramic-mug/' );
	const form = page.locator( 'form.cart' );
	await form.getByLabel( 'Brick red' ).check();
	await form.getByLabel( 'Paper wrap' ).check();
	await form.getByLabel( /^Handle/ ).selectOption( { index: 2 } );
	await form.getByLabel( 'Triangle' ).check();
	await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText(
		'$18.00'
	);
	await shoot( page, 'form-fields', page.locator( '.summary' ) );
} );
