import { expect, type Page } from '@playwright/test';
import { logIn } from './shopper';

/** Products of the test store that choices sell. */
const LONG = 600;
const SLEEVE = 601;
const LABELS = 602;
const SERVICE = 604;
const SHADE = { productId: 830, variationId: 831 };

const PER_ITEM = { per: 'host', count: 1 };
const CATALOG = { mode: 'catalog' };

const adds = ( role: string, productId: number, more: object = {} ) => ( {
	role,
	productId,
	units: PER_ITEM,
	price: CATALOG,
	fulfillment: 'virtual',
	...more,
} );

const shade = ( role: string ) =>
	adds( role, SHADE.productId, {
		variationId: SHADE.variationId,
		attributes: { pa_color: { ask: true } },
		fulfillment: 'loose',
	} );

const base = ( id: string, label: string, more: object = {} ) => ( {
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

const display = ( id: string, type: string, more: object ) => ( {
	id,
	kind: 'display',
	type,
	...more,
} );

/**
 * One node of every type that a form can have.
 *
 * @param imageId Of the media library.
 */
export const everyType = ( imageId: number ) => [
	display( 'about', 'section', {
		label: 'Your cable',
		content: 'Every cable is made to order.',
	} ),
	display( 'size', 'heading', { label: 'Size' } ),
	display( 'measure', 'paragraph', {
		content: 'Measure the distance.\n\nAdd a little for the bend.',
	} ),
	field( 'length', 'select', 'Length', {
		required: true,
		options: [
			base( 'standard', 'Standard' ),
			{
				id: 'long',
				label: 'Long',
				outcome: 'bindings',
				bindings: [ adds( 'length', LONG ) ],
			},
		],
	} ),
	field( 'width', 'number', 'Width in millimeters', {
		help: 'Measured at the plug.',
		constraints: { min: '0.5', max: '2000', step: '0.25' },
	} ),
	field( 'labels', 'number', 'Number of label sets', {
		constraints: { min: '0', max: '5' },
		bindings: [
			adds( 'labels', LABELS, { units: { per: 'answer', count: 1 } } ),
		],
	} ),
	display( 'line', 'separator', {} ),
	display( 'looks', 'heading', { label: 'Looks' } ),
	display( 'picture', 'image', {
		label: 'A gray square',
		imageId,
	} ),
	display( 'guide', 'html', {
		content: '<p>Read the <a href="/shop/">care guide</a> first.</p>',
	} ),
	field( 'material', 'radio', 'Material', {
		required: true,
		options: [
			base( 'cotton', 'Cotton', { help: 'Soft and matte.' } ),
			base( 'steel', 'Steel braid' ),
			{
				id: 'shaded',
				label: 'Cotton with a shade',
				outcome: 'bindings',
				bindings: [ shade( 'shade' ) ],
			},
		],
	} ),
	field( 'tint', 'swatch', 'Tint', {
		options: [
			base( 'red', 'Signal red', { color: '#c0392b' } ),
			base( 'white', 'White', { color: '#ffffff' } ),
			base( 'photo', 'Gray weave', { imageId } ),
			base( 'both', 'Gray blue', { color: '#5b7083', imageId } ),
		],
	} ),
	field( 'motifs', 'images', 'Motifs', {
		constraints: { maxSelected: 2 },
		options: [
			base( 'anchor', 'Anchor', { imageId } ),
			base( 'star', 'Star', { imageId } ),
			base( 'moon', 'Moon', { imageId } ),
		],
	} ),
	field( 'extras', 'checkboxes', 'Extras', {
		constraints: { minSelected: 1, maxSelected: 3 },
		options: [
			{
				id: 'spare',
				label: 'Spare shade',
				outcome: 'bindings',
				bindings: [ shade( 'spare' ) ],
			},
			{
				id: 'second',
				label: 'Second spare shade',
				outcome: 'bindings',
				bindings: [ shade( 'second' ) ],
			},
			base( 'gloss', 'Gloss finish' ),
		],
	} ),
	field( 'rooms', 'multiselect', 'Rooms', {
		options: [ 'Kitchen', 'Hall', 'Studio', 'Garage', 'Attic', 'Cellar' ]
			// The list scrolls when it is longer than its box.
			.flatMap( ( name ) => [ name, `${ name } two` ] )
			.map( ( name ) => base( name.replace( ' ', '' ), name ) ),
	} ),
	field( 'sleeve', 'toggle', 'Protective sleeve', {
		bindings: [ adds( 'sleeve', SLEEVE, { fulfillment: 'installed' } ) ],
	} ),
	field( 'engraving', 'text', 'Engraving', {
		placeholder: 'ABC123',
		constraints: { maxGraphemes: 12, charset: 'alphanumeric' },
	} ),
	field( 'note', 'textarea', 'Note for the workshop', {
		constraints: { maxGraphemes: 200 },
	} ),
	field( 'email', 'email', 'Email for the proof' ),
	field( 'site', 'url', 'Page with your logo' ),
	field( 'donation', 'amount', 'Donation', {
		constraints: { min: '0', max: '2500' },
		bindings: [
			adds( 'donation', SERVICE, {
				units: { per: 'group', count: 1 },
				price: { mode: 'answer' },
			} ),
		],
	} ),
	{
		id: 'offer',
		kind: 'slot',
		label: 'Accessories',
		required: false,
		source: { products: [ { productId: 300 }, { productId: 810 } ] },
		select: { min: 0, max: 2 },
		units: { per: 'group', min: 1, max: 2, step: 1, default: 1 },
		price: CATALOG,
		link: 'linked',
		fulfillment: 'loose',
	},
];

/** What steel makes impossible, one rule for each kind of effect. */
export const STEEL_RULES = [
	{
		id: 'steel',
		when: { eq: [ { field: 'material' }, 'steel' ] },
		reason: 'Steel cannot be printed or engraved.',
		then: [
			{ hide: { field: 'engraving' } },
			{ disable: { field: 'motifs' } },
			{ disable: { field: 'extras', option: 'gloss' } },
			{ require: { field: 'email' } },
		],
	},
	{
		id: 'steel-clip',
		when: { eq: [ { field: 'material' }, 'steel' ] },
		reason: 'The clip does not hold steel.',
		then: [ { exclude: { slot: 'offer', products: [ 810 ] } } ],
	},
];

export const control = ( page: Page, path: string ) =>
	page.locator( `[data-cwchoice-control="${ path }"]` );

export const NOTE = 'Size 3x4 -- "as drawn"\nand don\'t trim it...';

/**
 * Everything but the finish of the cable, in the order of the form.
 *
 * @param page
 * @param width    As a shopper of the shop writes it.
 * @param donation The same.
 */
export async function answerEverything(
	page: Page,
	width = '12.75',
	donation = '1,234.50'
): Promise< void > {
	const at = ( path: string ) => control( page, path );
	await at( 'length' ).getByLabel( 'Length' ).selectOption( 'long' );
	await at( 'width' ).getByRole( 'textbox' ).fill( width );
	await at( 'labels' ).getByRole( 'textbox' ).fill( '2' );
	await at( 'material' )
		.getByRole( 'radio', { name: /^Cotton \+/ } )
		.check();
	await at( 'tint' ).getByLabel( 'Gray blue' ).check();
	await at( 'motifs' ).getByLabel( 'Anchor' ).check();
	await at( 'motifs' ).getByLabel( 'Moon' ).check();
	await at( 'extras' ).getByLabel( 'Gloss finish' ).check();
	await at( 'rooms' ).getByLabel( 'Hall', { exact: true } ).check();
	await at( 'rooms' ).getByLabel( 'Cellar two' ).check();
	await at( 'sleeve' ).getByRole( 'checkbox' ).check();
	await at( 'engraving' ).getByRole( 'textbox' ).fill( 'BENCH7' );
	await at( 'note' ).getByRole( 'textbox' ).fill( NOTE );
	await at( 'email' ).getByRole( 'textbox' ).fill( 'alex@shop.test' );
	await at( 'site' )
		.getByRole( 'textbox' )
		.fill( 'https://shop.test/logo?a=1&b=2' );
	await at( 'donation' ).getByRole( 'textbox' ).fill( donation );
	await at( 'offer' ).getByRole( 'checkbox' ).first().check();
}

/**
 * That the form has every answer again, in the words of the shop.
 *
 * @param page
 * @param width    See answerEverything().
 * @param donation The same, without separators between thousands.
 */
export async function expectEverything(
	page: Page,
	width = '12.75',
	donation = '1234.50'
): Promise< void > {
	const texts = {
		width,
		labels: '2',
		engraving: 'BENCH7',
		note: NOTE,
		email: 'alex@shop.test',
		site: 'https://shop.test/logo?a=1&b=2',
		donation,
	};

	for ( const [ path, text ] of Object.entries( texts ) ) {
		await expect(
			control( page, path ).getByRole( 'textbox' )
		).toHaveValue( text );
	}

	await expect(
		control( page, 'length' ).getByLabel( 'Length' )
	).toHaveValue( 'long' );

	const chosen = {
		material: [ 'cotton' ],
		tint: [ 'both' ],
		motifs: [ 'anchor', 'moon' ],
		extras: [ 'gloss' ],
		rooms: [ 'Hall', 'Cellartwo' ],
		sleeve: [ '1' ],
		offer: [ '300' ],
	};

	for ( const [ path, values ] of Object.entries( chosen ) ) {
		const inputs = control( page, path ).locator( 'input:checked' );
		await expect( inputs ).toHaveCount( values.length );

		for ( const [ index, value ] of values.entries() ) {
			await expect( inputs.nth( index ) ).toHaveValue( value );
		}
	}
}

/**
 * Put a picture into the media library, as a manager would.
 *
 * @param page Of someone who is not the shopper.
 * @return Its ID.
 */
export async function uploadImage( page: Page ): Promise< number > {
	await logIn( page, 'manager' );
	const nonce = await page.request.get(
		'/wp-admin/admin-ajax.php?action=rest-nonce'
	);
	const picture = await page.evaluate( () => {
		const canvas = document.createElement( 'canvas' );
		canvas.width = 600;
		canvas.height = 600;
		const brush = canvas.getContext( '2d' );

		if ( brush ) {
			brush.fillStyle = '#7f8c8d';
			brush.fillRect( 0, 0, 600, 600 );
			brush.fillStyle = '#ecf0f1';
			brush.fillRect( 150, 150, 300, 300 );
		}

		return canvas.toDataURL( 'image/png' ).split( ',' )[ 1 ] ?? '';
	} );
	const answer = await page.request.post( '/wp-json/wp/v2/media', {
		headers: {
			'X-WP-Nonce': await nonce.text(),
			'Content-Disposition': 'attachment; filename="square.png"',
			'Content-Type': 'image/png',
		},
		data: Buffer.from( picture, 'base64' ),
	} );
	return ( await answer.json() ).id;
}
