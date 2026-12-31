import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import fixtures from '../fixtures/definitions.json';
import {
	api,
	expectCable,
	keyboard,
	lookUp,
	mouse,
	opened,
	panel,
	resultOf,
	saved,
	SCREEN,
	type Stored,
	writeCable,
} from './editor-steps';
import { button, logIn, rows } from './shopper';
import { expect, test } from './store';

const outline = ( page: Page ) =>
	page.getByRole( 'navigation', { name: 'Parts of the definition' } );
const preview = ( page: Page ) =>
	page.getByRole( 'region', { name: 'Preview', exact: true } );
const label = ( page: Page ) =>
	panel( page ).getByLabel( 'Label', { exact: true } ).first();

/**
 * Open a published definition of the fixtures, or one of its nodes.
 *
 * @param page
 * @param key  Without the revision.
 * @param node Its label.
 */
async function open( page: Page, key: string, node = '' ): Promise< void > {
	await page.goto( `${ SCREEN }&definition=${ key }` );
	await saved( page );

	if ( node ) {
		await outline( page ).getByRole( 'button', { name: node } ).click();
	}
}

async function publish( page: Page, press = mouse.press ): Promise< void > {
	await press( page.getByRole( 'button', { name: 'Publish…' } ) );
	const dialog = page.getByRole( 'dialog' );
	await press(
		dialog.getByRole( 'button', { name: 'Publish', exact: true } )
	);
	await expect( dialog ).toBeHidden();
}

test.beforeEach( ( { page } ) => logIn( page, 'manager' ) );

for ( const way of [ 'the mouse', 'the keyboard alone' ] ) {
	test( `a definition written with ${ way } is the one of the fixtures and sells`, async ( {
		page,
		store,
	} ) => {
		test.setTimeout( 150_000 );
		const hands = way === 'the mouse' ? mouse : keyboard( page );
		await store.useProductPage( 'classic' );
		await writeCable( page, hands );
		expectCable( ( await opened( page ) ).document );
		await publish( page, hands.press );
		await expect( page.getByText( /^Published · \d+$/ ) ).toBeVisible();

		await page.goto( '/product/cab/' );
		const form = page.locator( 'form.cart' );
		await hands.choose( form.locator( '#pa_finish' ), 'Black' );
		await hands.choose( form.getByLabel( /^Length/ ), 'Long (+ $9.00)' );
		await hands.press( form.getByRole( 'checkbox', { name: /^Sleeve/ } ) );
		await hands.type(
			form.getByRole( 'textbox', { name: 'Label text' } ),
			'BENCH'
		);
		await hands.press( form.getByRole( 'checkbox', { name: /^Adapter/ } ) );
		await hands.type( form.locator( 'input[name="quantity"]' ), '2' );
		await expect( form.locator( '[data-cwchoice-total]' ) ).toHaveText(
			'$121.20'
		);
		await hands.press( button( page ) );
		await expect( page.locator( '[data-cwchoice-status]' ) ).toContainText(
			'Added to your cart.'
		);
		expect( await rows( page ) ).toEqual( [
			'10500',
			'0',
			'0',
			'0',
			'1620',
		] );
	} );
}

test( 'a variation that is offered keeps its attributes, and can be published', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Add an adapter' );
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await lookUp( page, mouse, 'End' );
	const ends = resultOf( page, 'Ends' );
	await ends.getByRole( 'button', { name: 'Variations' } ).click();
	await ends.getByRole( 'button', { name: /Left/ } ).click();
	await expect( dialog.getByText( /^Added: / ) ).toBeVisible();
	await page.keyboard.press( 'Escape' );
	await saved( page );

	const { document } = await opened( page );
	expect( JSON.parse( document ).nodes[ 3 ].source.products ).toEqual( [
		{ productId: 300 },
		{
			productId: 200,
			variationId: 201,
			attributes: { pa_end: 'left' },
		},
	] );
	await publish( page );
	await expect( page.getByText( /^Published · \d+$/ ) ).toBeVisible();
} );

test( 'nothing is chosen from the results of an earlier search', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Add an adapter' );
	let answer = () => {};
	const isAnswered = new Promise< void >( ( resolve ) => {
		answer = resolve;
	} );
	await page.route( /products\/search\?.*search=Ends/, async ( route ) => {
		await isAnswered;
		await route.continue();
	} );
	await page.route( /products\/search\?.*search=Kit/, ( route ) =>
		route.abort()
	);
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	const dialog = page.getByRole( 'dialog' );
	const search = dialog.getByRole( 'searchbox' );
	const list = dialog.locator( '.cwchoice-picker__results' );
	const old = resultOf( page, 'Kit' ).getByRole( 'button' );
	await expect( old ).toBeVisible();

	// From the first letter on, with the mouse and with the keyboard.
	await search.fill( 'Ends' );
	expect( await list.getAttribute( 'aria-busy' ) ).toBe( 'true' );
	const place = await old.boundingBox();
	await page.mouse.click( ( place?.x ?? 0 ) + 20, ( place?.y ?? 0 ) + 10 );
	await search.focus();

	for ( let stop = 0; stop < 5; stop++ ) {
		await page.keyboard.press( 'Tab' );
		expect(
			await list.evaluate( ( element ) =>
				element.contains( element.ownerDocument.activeElement )
			)
		).toBe( false );
	}

	await search.focus();
	await expect( old ).toBeVisible();
	await expect( dialog.getByText( /^Added: / ) ).toHaveCount( 0 );

	answer();
	await expect( resultOf( page, 'Ends' ) ).toBeVisible();
	await expect( old ).toHaveCount( 0 );
	await expect( list ).not.toHaveAttribute( 'inert' );
	await expect( search ).toBeFocused();

	// A search that fails says so, and leaves nothing from before.
	await search.fill( 'Kit' );
	await expect( dialog.getByRole( 'status' ).first() ).not.toBeEmpty();
	await expect( dialog.getByRole( 'listitem' ) ).toHaveCount( 0 );
	await expect( dialog.getByRole( 'status' ).first() ).toContainText(
		/[a-z]{3}/
	);
	await expect( list ).not.toHaveAttribute( 'inert' );
	await search.fill( 'Adapter' );
	await resultOf( page, 'Adapter' ).getByRole( 'button' ).click();
	await expect( dialog.getByText( 'Added: Adapter' ) ).toBeVisible();
} );

test( 'the results stay in reach while more of them are loaded', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Add an adapter' );
	await page.route( /products\/search\?.*page=1\b/, async ( route ) => {
		const response = await route.fetch();
		await route.fulfill( {
			response,
			json: { ...( await response.json() ), pages: 2 },
		} );
	} );
	const isAsked = page.waitForRequest( /products\/search\?.*page=2\b/ );
	// Never answered.
	await page.route( /products\/search\?.*page=2\b/, () => {} );
	await panel( page ).getByRole( 'button', { name: 'Add products' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByRole( 'button', { name: 'Show more' } ).click();
	await isAsked;
	await resultOf( page, 'Kit' ).getByRole( 'button' ).click();
	await expect( dialog.getByText( 'Added: Kit' ) ).toBeVisible();
} );

test( 'a product that the shop refuses is named at its choice', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await store.patchCatalog( {
		300: { salesMode: 'retail' },
		601: { salesMode: 'retail' },
	} );
	await open( page, 'cable', 'Add an adapter' );
	await label( page ).fill( 'Adapters' );
	await saved( page );
	const problem = ( name: RegExp ) =>
		panel( page ).locator( '.cwchoice-errors' ).filter( { hasText: name } );
	await expect( problem( /^Adapter: / ) ).toBeVisible();
	await page.getByText( '2 problems keep this from being published' ).click();
	await page
		.locator( '.cwchoice-issues' )
		.getByRole( 'button', { name: 'Sleeve' } )
		.click();
	await expect( problem( /^Sleeve Blk: / ) ).toBeVisible();
} );

test( 'a product with required choices is named, whatever the link', async ( {
	page,
	store,
} ) => {
	await page.goto( SCREEN );
	const other = await api( page, '', {
		title: 'Engraved adapters',
		document: JSON.stringify( {
			schemaVersion: 1,
			id: 'engraved',
			revision: 1,
			preset: 'fields',
			targets: { include: [ { productId: 300 } ], exclude: [] },
			nodes: [
				{
					id: 'engraving',
					kind: 'field',
					type: 'text',
					label: 'Engraving',
					required: true,
				},
			],
			rules: [],
		} ),
	} );
	await api( page, '/engraved/publish', {
		lockVersion: other.lockVersion,
		expectedRevision: null,
	} );
	// In force from before anybody looked at that.
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Add an adapter' );
	const problem = panel( page )
		.locator( '.cwchoice-errors' )
		.filter( { hasText: /"Adapter" has required choices of its own/ } );

	await panel( page )
		.getByLabel( 'In the cart' )
		.selectOption( 'independent' );
	await expect( problem ).toBeVisible();
	await panel( page ).getByLabel( 'In the cart' ).selectOption( 'linked' );
	await saved( page );
	await expect( problem ).toBeVisible();
} );

test( 'parts that the screen does not know stay as they are', async ( {
	page,
	store,
} ) => {
	await store.publish( 'guided@3' );
	const before = JSON.parse(
		JSON.stringify( fixtures.definitions[ 'guided@3' ] )
	);
	await open( page, 'guided' );
	await expect(
		page
			.locator( '#cwchoice-editor' )
			.getByText( /parts that this screen cannot edit yet/ )
	).toBeVisible();
	await outline( page )
		.getByRole( 'button', { name: /^Source/ } )
		.click();
	await label( page ).fill( 'Another label' );
	await saved( page );

	const after = JSON.parse( ( await opened( page ) ).document );
	before.nodes[ 0 ].label = 'Another label';
	expect( { ...after, revision: before.revision } ).toStrictEqual( before );
} );

for ( const answer of [ 'Save mine as a copy', 'Load theirs, drop mine' ] ) {
	test( `two people change a definition: ${ answer }`, async ( {
		page,
		context,
		store,
	} ) => {
		await store.publish( 'cable@7' );
		const other = await context.newPage();
		await open( page, 'cable', 'Sleeve' );
		await open( other, 'cable', 'Sleeve' );
		await label( other ).fill( 'Theirs' );
		await saved( other );
		await label( page ).fill( 'Mine' );
		await expect( page.getByRole( 'alert' ) ).toContainText(
			'Your work is still here'
		);
		await expect( label( page ) ).toHaveValue( 'Mine' );
		await page.mouse.wheel( 0, 2000 );
		await expect(
			page.getByRole( 'button', { name: answer } )
		).toBeInViewport( { ratio: 1 } );
		await page.getByRole( 'button', { name: answer } ).click();
		await expect( page.getByRole( 'alert' ) ).toBeHidden();
		await saved( page );

		const sleeve = ( { document }: Stored ) =>
			JSON.parse( document ).nodes[ 1 ].label;
		expect( sleeve( await api( page, '/cable' ) ) ).toBe( 'Theirs' );

		if ( answer === 'Save mine as a copy' ) {
			const copy = await opened( page );
			expect( copy.key ).not.toBe( 'cable' );
			expect( copy.status ).toBe( 'draft' );
			expect( sleeve( copy ) ).toBe( 'Mine' );
		} else {
			await outline( page )
				.getByRole( 'button', { name: 'Theirs' } )
				.click();
			await label( page ).fill( 'After both' );
			await saved( page );
			expect( sleeve( await opened( page ) ) ).toBe( 'After both' );
		}
	} );
}

test( 'changes are saved after a pause, and nobody leaves without a warning before', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Sleeve' );
	let warnings = 0;
	page.on( 'dialog', async ( dialog ) => {
		expect( dialog.type() ).toBe( 'beforeunload' );
		warnings++;
		await dialog.dismiss();
	} );

	// Whatever the server is doing: the change is not stored yet. A slow typist gets a preview in between.
	const held: ( () => void )[] = [];
	await page.route( /definitions\/cable\?/, async ( route ) => {
		await new Promise< void >( ( go ) => held.push( go ) );
		await route.continue();
	} );
	await label( page ).press( 'End' );
	await label( page ).pressSequentially( ' of silk' );
	await expect( page.locator( '.cwchoice-save' ) ).not.toHaveText( 'Saved' );
	await page.goto( SCREEN ).catch( () => undefined );
	expect( warnings ).toBe( 1 );
	await expect( label( page ) ).toHaveValue( 'Sleeve of silk' );

	await expect.poll( () => held.length ).toBe( 1 );
	held.forEach( ( go ) => go() );
	await page.unrouteAll( { behavior: 'wait' } );
	await saved( page );

	// The words were one step.
	await page.keyboard.press( 'ControlOrMeta+z' );
	await expect( label( page ) ).toHaveValue( 'Sleeve' );
	await page.keyboard.press( 'ControlOrMeta+Shift+z' );
	await expect( label( page ) ).toHaveValue( 'Sleeve of silk' );
	await saved( page );
	await open( page, 'cable', 'Sleeve of silk' );
	expect( warnings ).toBe( 1 );
} );

test( 'a choice is copied into another definition with IDs of its own', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await store.publish( 'lamp@1' );
	await open( page, 'cable' );
	const item = outline( page ).getByRole( 'button', { name: /^Length/ } );
	await item.focus();
	await page.keyboard.press( 'ControlOrMeta+c' );
	await open( page, 'lamp' );
	const { document: before } = await opened( page );
	await outline( page )
		.getByRole( 'button', { name: 'Where it applies' } )
		.focus();
	await page.keyboard.press( 'ControlOrMeta+v' );
	await expect( item ).toBeVisible();
	await saved( page );

	const { nodes } = JSON.parse( ( await opened( page ) ).document );
	const [ length ] = fixtures.definitions[ 'cable@7' ].nodes;
	expect( nodes ).toHaveLength( JSON.parse( before ).nodes.length + 1 );
	const { id, options, ...others } = nodes.at( -1 );
	expect( id ).not.toBe( 'length' );
	expect( others ).toEqual( {
		kind: 'field',
		type: 'select',
		label: 'Length',
		required: true,
	} );
	expect(
		options.map( ( option: { label: string } ) => option.label )
	).toEqual( length?.options?.map( ( option ) => option.label ) );
} );

test( 'the library finds a definition and carries out what a row offers', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await store.publish( 'lamp@1' );
	await page.goto( SCREEN );
	const lines = page.locator( '.cwchoice-library tbody tr' );
	await expect( lines ).toHaveCount( 2 );
	await page.getByLabel( 'Label of a choice' ).fill( 'adapter' );
	await expect( lines ).toHaveCount( 1 );
	await expect( lines ).toContainText( 'cable' );

	const row = lines.first();
	const press = ( name: string ) =>
		row.getByRole( 'button', { name: new RegExp( `^${ name }` ) } ).click();
	const confirm = ( name: string ) =>
		page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name, exact: true } )
			.click();

	const download = page.waitForEvent( 'download' );
	await press( 'Export' );
	const file = await ( await download ).createReadStream();
	const parts: Buffer[] = [];
	for await ( const part of file ) {
		parts.push( part as Buffer );
	}
	expect( JSON.parse( Buffer.concat( parts ).toString() ) ).toStrictEqual(
		fixtures.definitions[ 'cable@7' ]
	);

	await press( 'Pause' );
	await confirm( 'Pause' );
	await expect( row ).toContainText( 'Paused' );
	await press( 'Resume' );
	await confirm( 'Resume' );
	await expect( row ).toContainText( 'Published' );
	await press( 'Clone' );
	await expect( lines ).toHaveCount( 2 );

	const trash = async ( status: string ) => {
		await lines
			.filter( { hasText: status } )
			.getByRole( 'button', { name: /^Trash/ } )
			.click();
		await confirm( 'Move to the trash' );
	};
	await trash( 'Published' );
	await expect( page.getByRole( 'dialog' ) ).toContainText(
		'Pause it first'
	);
	await confirm( 'Cancel' );
	await trash( 'Draft' );
	await expect( lines ).toHaveCount( 1 );
	await expect( row ).toContainText( 'Published' );

	await page.getByRole( 'link', { name: /^Trash \(1\)/ } ).click();
	await expect( row ).toContainText( '(copy)' );
	await press( 'Restore' );
	await expect( lines ).toHaveCount( 0 );
} );

test( 'a rule made of labels works in the preview and is explained to staff', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable' );
	await outline( page ).getByRole( 'button', { name: 'Add a rule' } ).click();
	const main = panel( page );
	const condition = main.getByRole( 'region', { name: 'If' } );
	await condition.getByRole( 'combobox' ).nth( 2 ).selectOption( 'Standard' );
	const effect = main.getByRole( 'region', { name: 'Then' } );
	await effect
		.getByRole( 'combobox' )
		.nth( 1 )
		.selectOption( { label: 'Sleeve' } );
	await saved( page );

	const form = preview( page );
	await expect( form.getByLabel( /^Sleeve/ ) ).toBeVisible();
	await form
		.getByLabel( /^Length/ )
		.selectOption( { label: 'Standard + $0.00' } );
	await expect( form.getByLabel( /^Sleeve/ ) ).toBeHidden();
	await expect(
		form.getByRole( 'row', { name: /Length.*Standard.*Sleeve.*applies/ } )
	).toBeVisible();
	await expect( form.getByRole( 'row', { name: /^Total/ } ) ).toContainText(
		'$'
	);
	await expect( form.getByText( /^CAB-/ ) ).toBeVisible();
} );

test( 'an old revision is compared in words and published again', async ( {
	page,
	store,
} ) => {
	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Sleeve' );
	await label( page ).fill( 'Protective sleeve' );
	await saved( page );
	await publish( page );
	await page.getByRole( 'button', { name: 'More', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: 'Revisions' } ).click();
	const dialog = page.getByRole( 'dialog' ).first();
	await dialog
		.getByLabel( 'Revision', { exact: true } )
		.selectOption( { index: 1 } );
	const changes = dialog.getByRole( 'region', { name: 'Differences' } );
	await expect( changes ).toContainText( 'Protective sleeve' );
	await expect( changes ).not.toContainText( /[{}"]/ );
	await dialog
		.getByRole( 'button', { name: 'Publish this revision again' } )
		.click();
	await page
		.getByRole( 'dialog' )
		.last()
		.getByRole( 'button', { name: 'Roll back' } )
		.click();
	await expect( page.getByRole( 'dialog' ) ).toBeHidden();

	await page.goto( '/product/cab/' );
	await expect(
		page.getByRole( 'checkbox', { name: /^Sleeve/ } )
	).toBeVisible();
} );

test( 'a publication for many products shows how far it is, survives a lost answer and can be stopped', async ( {
	page,
	store,
} ) => {
	const answers: ( number | 'lost' | 'held' )[] = [
		1200,
		'lost',
		2400,
		'held',
	];
	let release = () => {};
	await page.clock.install();
	await page.route( /definitions\/cable\/publish/, async ( route ) => {
		let answer = answers.shift();

		if ( answer === undefined ) {
			await route.continue();
			return;
		}

		if ( answer === 'lost' ) {
			await route.abort();
			return;
		}

		if ( answer === 'held' ) {
			await new Promise< void >( ( resolve ) => {
				release = resolve;
			} );
			answer = 3600;
		}

		await route.fulfill( {
			status: 202,
			json: {
				message: '',
				checked: answer,
				total: 5000,
				issues: [],
				problems: [],
			},
		} );
	} );

	await store.publish( 'cable@7' );
	await open( page, 'cable', 'Sleeve' );
	await label( page ).fill( 'Cover' );
	await saved( page );
	const opener = page.getByRole( 'button', { name: 'Publish…' } );
	const dialog = page.getByRole( 'dialog' );
	const confirm = dialog.getByRole( 'button', {
		name: 'Publish',
		exact: true,
	} );
	const cancel = dialog.getByRole( 'button', { name: 'Cancel' } );
	const status = dialog.getByRole( 'status' );
	await opener.click();
	await confirm.click();

	// The first answer, the lost one and its repetition, and the one that does not come yet.
	await expect( dialog ).toContainText( '1,200 of 5,000 products checked' );
	await expect( status ).toContainText( 'Trying again' );
	await page.clock.fastForward( 1000 );
	await expect( dialog ).toContainText( '2,400 of 5,000 products checked' );
	await expect( status ).toHaveText( /^Checking every product/ );
	await expect( status ).not.toContainText( '2,400' );
	await expect( confirm ).toBeFocused();

	// A screen reader is told now and then.
	await page.clock.fastForward( 20_000 );
	await expect( status ).toContainText( '2,400 of 5,000' );
	const { violations } = await new AxeBuilder( { page } )
		.include( '.cwchoice-dialog' )
		.analyze();
	expect( violations.map( ( { id } ) => id ) ).toEqual( [] );

	await cancel.click();
	await expect( status ).toContainText( 'Stopping' );
	await expect( cancel ).toBeFocused();
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeVisible();
	release();
	await expect( dialog ).toBeHidden();
	await expect( opener ).toBeFocused();
	await expect( page.getByText( 'Published · 7' ) ).toBeVisible();

	// The same again, and this time it comes to the end.
	answers.push( 4800 );
	await opener.click();
	await confirm.click();
	await expect( dialog ).toBeHidden();
	await expect( page.getByText( 'Published · 8' ) ).toBeVisible();
} );

test( 'no serious accessibility finding on any part of the screen', async ( {
	page,
	store,
} ) => {
	test.setTimeout( 120_000 );
	const check = async ( part: string ) => {
		const { violations } = await new AxeBuilder( { page } )
			.include( '#cwchoice-editor' )
			.analyze();
		expect(
			violations
				.filter( ( { impact } ) =>
					[ 'serious', 'critical' ].includes( impact ?? '' )
				)
				.map( ( { id, nodes } ) => [
					part,
					id,
					nodes.map( ( node ) => node.html ),
				] )
		).toEqual( [] );
	};
	const checkDialog = async ( part: string ) => {
		const { violations } = await new AxeBuilder( { page } )
			.include( '.cwchoice-dialog' )
			.analyze();
		expect(
			violations
				.filter( ( { impact } ) =>
					[ 'serious', 'critical' ].includes( impact ?? '' )
				)
				.map( ( { id, nodes } ) => [
					part,
					id,
					nodes.map( ( node ) => node.html ),
				] )
		).toEqual( [] );
	};

	await page.goto( SCREEN );
	await expect( page.getByRole( 'link', { name: /^Fields/ } ) ).toBeVisible();
	await check( 'empty library' );
	await store.publish( 'cable@7' );
	await page.goto( SCREEN );
	await expect( page.getByRole( 'table' ) ).toBeVisible();
	await check( 'library' );

	await open( page, 'cable' );
	await expect( preview( page ).getByLabel( /^Length/ ) ).toBeVisible();

	for ( const part of [
		'Where it applies',
		'Length',
		'Label text',
		'Add an adapter',
		'Translations',
		'Settings',
	] ) {
		await outline( page )
			.getByRole( 'button', { name: new RegExp( `^${ part }` ) } )
			.click();
		await check( part );
	}

	await preview( page )
		.getByLabel( /^Length/ )
		.selectOption( { index: 2 } );
	await expect(
		preview( page ).getByRole( 'table', { name: 'Price steps' } )
	).toBeVisible();
	await check( 'preview with staff details' );
	await outline( page ).getByRole( 'button', { name: 'Add a rule' } ).click();
	await check( 'rule' );
	await saved( page );
	await page.getByRole( 'button', { name: 'Publish…' } ).click();
	await expect(
		page.getByText( /keeps? this from being/ ).last()
	).toBeVisible();
	await checkDialog( 'publish dialog with a problem' );
	await page.keyboard.press( 'Escape' );
	await outline( page ).getByRole( 'button', { name: 'Settings' } ).click();
	await panel( page ).getByLabel( 'Preset' ).selectOption( { index: 1 } );
	await page.keyboard.press( 'ControlOrMeta+z' );
	await page.keyboard.press( 'ControlOrMeta+z' );
	await saved( page );
	await outline( page ).getByRole( 'button', { name: 'Sleeve' } ).click();
	await panel( page ).getByRole( 'button', { name: 'Replace' } ).click();
	await expect(
		page.getByRole( 'dialog' ).getByRole( 'listitem' ).first()
	).toBeVisible();
	await checkDialog( 'choice of a product' );
} );
