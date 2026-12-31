import { describe, expect, it } from 'vitest';

import {
	money,
	type MoneyFormat,
	parseAmount,
	parseDecimal,
	parsePercent,
	printAmount,
	printPercent,
} from '../../assets/src/editor/model/amounts';
import {
	changeType,
	clipOf,
	copyDocument,
	pasteNodes,
	printClip,
	readClip,
	removeNode,
	removeOption,
	removeProduct,
} from '../../assets/src/editor/model/edits';
import {
	historyOf,
	reduceHistory,
} from '../../assets/src/editor/model/history';
import { pathOfPart } from '../../assets/src/editor/model/issues';
import {
	type JsonObject,
	objectAt,
	objectsAt,
	parseJson,
	printJson,
	textAt,
} from '../../assets/src/editor/model/json';
import { withPriceMode } from '../../assets/src/editor/model/nodes';
import fixtures from '../fixtures/definitions.json';

const DOLLARS: MoneyFormat = {
	decimals: 2,
	symbol: '$',
	position: 'left',
	decimal: '.',
	group: ',',
};
const EUROS: MoneyFormat = {
	decimals: 2,
	symbol: '€',
	position: 'right_space',
	decimal: ',',
	group: '.',
};

const fixture = ( key: keyof typeof fixtures.definitions ): JsonObject =>
	parseJson( JSON.stringify( fixtures.definitions[ key ] ) ) as JsonObject;

const nodeIds = ( document: JsonObject ) =>
	objectsAt( document, 'nodes' ).map( ( node ) => textAt( node, 'id' ) );

/**
 * The guided definition with one more rule.
 *
 * @param when Its condition.
 */
const withRule = ( when: JsonObject ): JsonObject => ( {
	...fixture( 'guided@3' ),
	rules: [ { id: 'r', when, then: [ { hide: { slot: 'offer' } } ] } ],
} );

/**
 * What the condition of that rule becomes without the choice of the source.
 *
 * @param when Before.
 */
const afterRemoval = ( when: JsonObject ) =>
	objectsAt( removeNode( withRule( when ), 0 ), 'rules' )[ 0 ]?.when;

describe( 'JSON of a document', () => {
	it( 'keeps what JavaScript would write differently', () => {
		const text =
			'{"id":"a","future":{"exact":1.50,"long":12345678901234567890,"e":1e3,"text":"1.50 \\"2.0\\""},"n":[1,-2,0]}';

		expect( printJson( parseJson( text ) ) ).toBe( text );
	} );
} );

describe( 'History', () => {
	const start = historyOf( { title: '', document: {} } );
	const type = (
		history: typeof start,
		title: string,
		at: number,
		field = 'title'
	) =>
		reduceHistory( history, {
			type: 'edit',
			content: { title, document: history.present.document },
			at,
			field,
		} );
	const undo = ( history: typeof start ) =>
		reduceHistory( history, { type: 'undo' } );

	it( 'joins the letters of one field into one step', () => {
		const typed = type(
			type( type( start, 'a', 0 ), 'ab', 400 ),
			'abc',
			900
		);

		expect( undo( typed ).present.title ).toBe( '' );
		expect(
			reduceHistory( undo( typed ), { type: 'redo' } ).present.title
		).toBe( 'abc' );
	} );

	it( 'starts a step after a pause, in another field and after an undo', () => {
		const first = type( start, 'a', 0 );

		expect( undo( type( first, 'ab', 5000 ) ).present.title ).toBe( 'a' );
		expect( undo( type( first, 'ab', 10, 'other' ) ).present.title ).toBe(
			'a'
		);
		expect(
			undo( type( undo( type( first, 'ab', 5000 ) ), 'ax', 5010 ) )
				.present.title
		).toBe( 'a' );
	} );

	it( 'forgets what was undone with the next edit, and no edit is no step', () => {
		const typed = type( undo( type( start, 'a', 0 ) ), 'b', 10 );

		expect( typed.future ).toEqual( [] );
		expect( type( typed, 'b', 9000 ) ).toBe( typed );
	} );
} );

describe( 'Amounts', () => {
	it( 'reads and writes the format of the shop without a float', () => {
		expect( parseAmount( '1.15', DOLLARS ) ).toBe( 115 );
		expect( parseAmount( '1.234,5', EUROS ) ).toBe( 123450 );
		expect( parseAmount( '90071992547409.91', DOLLARS ) ).toBe(
			9007199254740991
		);
		expect( printAmount( 9007199254740991, DOLLARS ) ).toBe(
			'90071992547409.91'
		);
		expect( money( 123456789, EUROS ) ).toBe( '1.234.567,89\u00a0€' );
		expect( money( 5, { ...DOLLARS, decimals: 3 } ) ).toBe( '$0.005' );
		expect( money( 5, { ...DOLLARS, decimals: 0 } ) ).toBe( '$5' );
	} );

	it( 'refuses what is no exact amount', () => {
		const refused = [
			'',
			'-1',
			'1.005',
			'1,2',
			'abc',
			'1e2',
			'90071992547409.92',
		].filter( ( text ) => parseAmount( text, DOLLARS ) === null );

		expect( refused ).toHaveLength( 7 );
	} );

	it( 'keeps percentages as basis points', () => {
		expect( parsePercent( '33.33', DOLLARS ) ).toBe( 3333 );
		expect( parsePercent( '12,5', EUROS ) ).toBe( 1250 );
		expect( parsePercent( '0.001', DOLLARS ) ).toBeNull();
		expect( printPercent( 1250, EUROS ) ).toBe( '12,5' );
		expect( printPercent( 9000, DOLLARS ) ).toBe( '90' );
	} );

	it( 'writes decimals of limits in one way', () => {
		expect( parseDecimal( '-1.234,50', EUROS ) ).toBe( '-1234.5' );
		expect( parseDecimal( '-0', DOLLARS ) ).toBe( '0' );
		expect( parseDecimal( '007.0', DOLLARS ) ).toBe( '7' );
	} );
} );

describe( 'Deleting', () => {
	const source: JsonObject = { field: 'source' };

	it( 'takes a node out of rules, translations and the example', () => {
		const before = {
			...fixture( 'guided@3' ),
			translations: {
				de_DE: {
					'source.label': 'Quelle',
					'source.alpha.label': 'Alpha',
					'lead.label': 'Leitung',
					'rules.lead-alpha.reason': 'Schmal',
				},
				fr_FR: { 'source.label': 'Source' },
			},
			example: {
				answers: { source: 'alpha', other: 'x' },
				choices: [ { path: 'lead', productId: 200 } ],
			},
		};
		const after = removeNode( before, 0 );

		expect( nodeIds( after ) ).toEqual( [ 'lead', 'offer' ] );
		expect( after.rules ).toEqual( [] );
		expect( after.translations ).toEqual( {
			de_DE: { 'lead.label': 'Leitung' },
		} );
		expect( after.example ).toEqual( {
			answers: { other: 'x' },
			choices: [ { path: 'lead', productId: 200 } ],
		} );
	} );

	it( 'leaves a rule alone that does not name the node', () => {
		const before = fixture( 'guided@3' );
		expect( removeNode( before, 2 ).rules ).toEqual( before.rules );
	} );

	it( 'keeps when the rest of a condition holds', () => {
		const alpha = { eq: [ source, 'alpha' ] };
		const other = { gt: [ { host: 'quantity' }, 2 ] };

		expect( afterRemoval( { any: [ alpha, other ] } ) ).toEqual( {
			any: [ other ],
		} );
		expect( afterRemoval( { all: [ alpha, other ] } ) ).toBeUndefined();
		expect(
			afterRemoval( { all: [ { isUnset: source }, other ] } )
		).toEqual( { all: [ other ] } );
		// The opposite of what cannot be said does not hold either.
		expect( afterRemoval( { not: alpha } ) ).toBeUndefined();
		expect( afterRemoval( { any: [ { not: alpha }, other ] } ) ).toEqual( {
			any: [ other ],
		} );
		expect( afterRemoval( { not: { all: [ alpha, other ] } } ) ).toEqual( {
			not: { all: [ other ] },
		} );
		// It holds for every purchase now, because nobody can answer.
		expect( afterRemoval( { isUnset: source } ) ).toEqual( {
			gte: [ { host: 'quantity' }, 1 ],
		} );
	} );

	it( 'does not touch a condition that it does not know', () => {
		const unknown = { nearly: [ source, 'alpha' ] };
		expect( afterRemoval( unknown ) ).toEqual( unknown );
	} );

	it( 'takes an option out of the settings and the comparisons', () => {
		const document = withRule( {
			any: [
				{ in: [ source, [ 'alpha', 'beta' ] ] },
				{ ne: [ source, 'alpha' ] },
				{ eq: [ source, 'alpha' ] },
			],
		} );
		const [ first = {}, ...nodes ] = objectsAt( document, 'nodes' );
		const after = removeOption(
			{
				...document,
				nodes: [
					{ ...first, default: 'alpha', relativeTo: 'alpha' },
					...nodes,
				],
			},
			0,
			0
		);

		expect( objectsAt( after, 'rules' )[ 0 ]?.when ).toEqual( {
			any: [ { in: [ source, [ 'beta' ] ] }, { isSet: source } ],
		} );
		expect( objectsAt( after, 'nodes' )[ 0 ] ).not.toHaveProperty(
			'default'
		);
		expect( objectsAt( after, 'nodes' )[ 0 ] ).not.toHaveProperty(
			'relativeTo'
		);
	} );

	it( 'takes a product out of the allowlists', () => {
		const after = removeProduct( fixture( 'guided@3' ), 1, 0 );
		expect( objectsAt( after, 'rules' )[ 0 ]?.then ).toEqual( [
			{ allowOnly: { slot: 'lead', products: [ 202 ] } },
		] );
	} );
} );

describe( 'Copies', () => {
	it( 'gives a pasted node new IDs everywhere and brings its translations', () => {
		const source = {
			...fixture( 'lamp@1' ),
			translations: { de_DE: { 'mounting.loose.label': 'Lose' } },
		};
		const nodes = objectsAt( source, 'nodes' );
		const clip = readClip(
			printClip(
				clipOf(
					{
						...source,
						nodes: [
							{
								...nodes[ 0 ],
								default: 'loose',
								relativeTo: 'loose',
							},
						],
					},
					0
				)
			)
		);
		const after = pasteNodes( source, 1, clip! );
		const copy = objectsAt( after, 'nodes' )[ 1 ] ?? {};
		const options = objectsAt( copy, 'options' );
		const roles = options.map( ( option ) =>
			objectsAt( option, 'bindings' ).map( ( { role } ) => role )
		);

		expect( nodeIds( after ) ).toHaveLength( 4 );
		expect( copy.id ).toMatch( /^n_[0-9a-z]{12}$/ );
		expect( new Set( options.map( ( { id } ) => id ) ).size ).toBe( 6 );
		expect( copy.default ).toBe( options[ 2 ]?.id );
		expect( copy.relativeTo ).toBe( options[ 2 ]?.id );
		// The options of one choice share the role of the clip, and still do.
		expect( roles[ 2 ]?.[ 0 ] ).toMatch( /^b_/ );
		expect( roles[ 2 ]?.[ 0 ] ).toBe( roles[ 3 ]?.[ 0 ] );
		expect( after.translations ).toEqual( {
			de_DE: {
				'mounting.loose.label': 'Lose',
				[ `${ copy.id }.${ options[ 2 ]?.id }.label` ]: 'Lose',
			},
		} );
		expect( readClip( '{"nodes":[]}' ) ).toBeNull();
		expect( readClip( 'text' ) ).toBeNull();
	} );

	it( 'renames what the rules of a copied definition name', () => {
		const before = fixture( 'guided@3' );
		const after = copyDocument( {
			...before,
			replaces: 'wide',
			translations: { de_DE: { 'rules.lead-beta.reason': 'Breit' } },
			example: {
				definitionRevision: 'guided@3',
				answers: { source: 'beta' },
				choices: [ { path: 'lead', answers: { engraving: 'A' } } ],
			},
		} );
		const [ source, lead ] = objectsAt( after, 'nodes' );
		const beta = objectsAt( source, 'options' )[ 1 ]?.id;
		const [ , rule ] = objectsAt( after, 'rules' );
		const child = objectsAt( lead, 'children' )[ 0 ]?.id;

		expect( after.id ).toMatch( /^d_/ );
		expect( after.replaces ).toBe( 'wide' );
		expect( rule?.when ).toEqual( { eq: [ { field: source?.id }, beta ] } );
		expect( rule?.then ).toEqual( [
			{ allowOnly: { slot: lead?.id, products: [ 203 ] } },
		] );
		expect( after.translations ).toEqual( {
			de_DE: { [ `rules.${ rule?.id }.reason` ]: 'Breit' },
		} );
		expect( after.example ).toEqual( {
			definitionRevision: `${ after.id }@1`,
			answers: { [ `${ source?.id }` ]: beta },
			choices: [ { path: lead?.id, answers: { [ `${ child }` ]: 'A' } } ],
		} );
	} );

	it( 'lets rules follow a choice that takes several answers now', () => {
		const before = fixture( 'guided@3' );
		const [ first = {}, ...nodes ] = objectsAt( before, 'nodes' );
		const after = changeType(
			{
				...before,
				nodes: [ { ...first, relativeTo: 'beta' }, ...nodes ],
			},
			0,
			'checkboxes'
		);
		expect( objectsAt( after, 'nodes' )[ 0 ] ).not.toHaveProperty(
			'relativeTo'
		);
		expect( objectsAt( after, 'rules' )[ 0 ]?.when ).toEqual( {
			contains: [ { field: 'source' }, 'alpha' ],
		} );
	} );
} );

describe( 'Unknown parts', () => {
	it( 'stay as they are through every edit', () => {
		const strange: JsonObject = {
			id: 'later',
			kind: 'timetable',
			slots: [ { at: '09:00' } ],
		};
		const before: JsonObject = {
			...fixture( 'guided@3' ),
			future: { a: [ 1, null ] },
		};
		const nodes = [
			...objectsAt( before, 'nodes' ).map( ( node ) => ( {
				...node,
				note: 'kept',
			} ) ),
			strange,
		];
		const after = pasteNodes(
			removeNode( { ...before, nodes }, 0 ),
			1,
			clipOf( { ...before, nodes }, 1 )
		);
		const [ lead, copy ] = objectsAt( after, 'nodes' );

		expect( after.future ).toBe( before.future );
		expect( objectsAt( after, 'nodes' ).at( -1 ) ).toBe( strange );
		expect( lead ).toBe( nodes[ 1 ] );
		expect( copy?.note ).toBe( 'kept' );
		expect( objectAt( copy, 'source' ) ).toEqual(
			objectAt( lead, 'source' )
		);
	} );
} );

describe( 'products that the shop refuses', () => {
	const document: JsonObject = {
		nodes: [
			{
				id: 'a',
				options: [
					{ id: 'x' },
					{ id: 'y', bindings: [ { role: 'r', productId: 7 } ] },
				],
			},
			{ id: 'b', bindings: [ { role: 's', productId: 8 } ] },
			{
				id: 'c',
				source: {
					products: [
						{ productId: 1 },
						{ productId: 2, variationId: 3 },
					],
				},
				children: [ { id: 'd', bindings: [ { role: 't' } ] } ],
			},
		],
	};

	it( 'finds the place that offers them', () => {
		expect( pathOfPart( document, 'r', 7 ) ).toBe(
			'nodes/0/options/1/bindings/0'
		);
		expect( pathOfPart( document, 's', 8 ) ).toBe( 'nodes/1/bindings/0' );
		expect( pathOfPart( document, 'c', 3 ) ).toBe(
			'nodes/2/source/products/1'
		);
		expect( pathOfPart( document, 'c', 9 ) ).toBe( 'nodes/2' );
		expect( pathOfPart( document, 't', 4 ) ).toBe( 'nodes/2' );
		expect( pathOfPart( document, 'host', 1 ) ).toBeNull();
	} );
} );

describe( 'price of an accessory', () => {
	it( 'follows a sale from the start and as long as the merchant wants it', () => {
		const start = withPriceMode( { mode: 'catalog' }, 'percentOff', true );
		expect( start.saleCap ).toBe( true );
		expect( withPriceMode( start, 'fixed', true ).saleCap ).toBe( true );
		const { saleCap, ...without } = start;
		expect( saleCap ).toBe( true );
		expect(
			withPriceMode( without, 'fixed', true ).saleCap
		).toBeUndefined();
		expect(
			withPriceMode( { mode: 'catalog' }, 'percentOff' ).saleCap
		).toBeUndefined();
	} );
} );
