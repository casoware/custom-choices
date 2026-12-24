import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import {
	isFinal,
	Server,
	Unavailable,
	type Config,
} from '../../assets/src/configurator/server';

const config = {
	quoteUrl: '/quote',
	formUrl: '/form',
	storeUrl: '/cart',
	storeNonce: 'old',
	restNonce: '',
} as Config;

const operation = {
	op: 'add',
	requestId: 'r',
	selection: '{}',
	quoteFingerprint: 'q',
} as const;

const refusal = ( status: number, error: string, more = {} ) =>
	reply( status, {
		code: `cwchoice_${ error }`,
		data: { issues: [ { error, path: '', message: error } ], ...more },
	} );

const selection = { quantity: 1, answers: {}, choices: [] };

function reply( status: number, body: unknown, headers = {} ): Response {
	return new Response( JSON.stringify( body ), {
		status,
		headers: { 'Content-Type': 'application/json', ...headers },
	} );
}

function answers( ...responses: ( Response | Error )[] ) {
	const fetch = vi.fn< typeof globalThis.fetch >( async () => {
		const next = responses.shift();

		if ( ! next || next instanceof Error ) {
			throw next ?? new Error( 'One request too many' );
		}

		return next;
	} );
	vi.stubGlobal( 'fetch', fetch );
	return fetch;
}

afterEach( () => vi.unstubAllGlobals() );

describe( 'Server', () => {
	it( 'repeats an operation unchanged when the nonce of the page is too old', async () => {
		const fetch = answers(
			reply( 403, { code: 'woocommerce_rest_invalid_nonce' } ),
			reply( 200, {}, { Nonce: 'new' } ),
			reply( 200, {} )
		);

		await expect(
			new Server( config ).operate( operation )
		).resolves.toEqual( { done: true } );

		const [ first, , second ] = fetch.mock.calls.map(
			( call ) => call[ 1 ]
		);
		expect( second?.body ).toBe( first?.body );
		expect( second?.headers ).toMatchObject( { Nonce: 'new' } );
	} );

	it( 'does not repeat what the plugin refused', async () => {
		const issues = [ { error: 'x', path: '', message: 'No' } ];
		const fetch = answers(
			reply( 403, { code: 'cwchoice_x', data: { issues } } )
		);

		await expect(
			new Server( config ).operate( operation )
		).resolves.toEqual( { done: false, issues, groups: [] } );
		expect( fetch ).toHaveBeenCalledOnce();
	} );

	describe( 'without an answer', () => {
		beforeEach( () => {
			vi.useFakeTimers();
			vi.stubGlobal( 'window', globalThis );
		} );
		afterEach( () => vi.useRealTimers() );

		const run = async ( onRetry = () => {} ) => {
			const result = new Server( config )
				.operate( operation, onRetry )
				.catch( ( error ) => error );
			await vi.runAllTimersAsync();
			return result;
		};

		it( 'sends the same operation again and says so', async () => {
			const fetch = answers(
				new TypeError( 'offline' ),
				new Response( '<h1>Gateway timeout</h1>', { status: 504 } ),
				reply( 200, {} )
			);
			const onRetry = vi.fn();

			expect( await run( onRetry ) ).toEqual( { done: true } );
			expect( onRetry ).toHaveBeenCalledTimes( 2 );
			expect(
				new Set( fetch.mock.calls.map( ( call ) => call[ 1 ]?.body ) )
					.size
			).toBe( 1 );
		} );

		it( 'waits for a cart that another request holds', async () => {
			answers( refusal( 409, 'lease_busy' ), reply( 200, {} ) );
			expect( await run() ).toEqual( { done: true } );
		} );

		it( 'gives up after three attempts', async () => {
			const fetch = answers( ...Array( 3 ).fill( new TypeError( 'x' ) ) );
			expect( await run() ).toEqual( new Unavailable( 'network', true ) );
			expect( fetch ).toHaveBeenCalledTimes( 3 );
		} );

		it.each( [
			[ 'a refusal', refusal( 409, 'quote_changed' ) ],
			[ 'a failed write', refusal( 500, 'commit_failed' ) ],
			[ 'too many requests', reply( 429, {} ) ],
			[ 'an error of WooCommerce', reply( 400, { code: 'x' } ) ],
		] )( 'does not repeat %s', async ( name, response ) => {
			const fetch = answers( response );
			await run();
			expect( { name, calls: fetch.mock.calls.length } ).toEqual( {
				name,
				calls: 1,
			} );
		} );

		it( 'does not insist when the page stays too old', async () => {
			const old = () => reply( 403, { code: 'woocommerce_rest_x' } );
			answers( old(), reply( 200, {} ), old() );
			expect( await run() ).toEqual( new Unavailable( 'login' ) );
		} );
	} );

	it( 'tells what a refusal leaves open and what is in the cart', async () => {
		const groups = [ { id: 'g', version: 3, requestId: 'other' } ];
		const cart = { extensions: { 'casoware-custom-choices': { groups } } };
		answers(
			refusal( 409, 'cart_conflict', { cart } ),
			refusal( 500, 'commit_failed' )
		);
		const server = new Server( config );
		const conflict = await server.operate( operation );
		expect( conflict ).toMatchObject( { done: false, groups } );
		expect( isFinal( conflict ) ).toBe( true );
		expect( isFinal( await server.operate( operation ) ) ).toBe( false );
	} );

	it.each( [
		[ 'network', true, new TypeError( 'offline' ) ],
		[
			'network',
			true,
			new Response( '<h1>Bad gateway</h1>', { status: 502 } ),
		],
		[ 'limit', false, reply( 429, {} ) ],
		[ 'login', false, reply( 403, { code: 'rest_cookie_invalid_nonce' } ) ],
	] )(
		'tells %s apart from an answer',
		async ( reason, isSilent, response ) => {
			answers( response );
			const quote = new Server( config ).quote(
				selection,
				1,
				'',
				new AbortController().signal
			);

			await expect( quote ).rejects.toEqual(
				new Unavailable( reason as Unavailable[ 'reason' ], isSilent )
			);
		}
	);

	it( 'takes an invalid quote as an answer', async () => {
		answers(
			reply( 422, {
				sequence: 1,
				valid: false,
				issues: [],
				controls: [],
			} )
		);

		await expect(
			new Server( config ).quote(
				selection,
				1,
				'',
				new AbortController().signal
			)
		).resolves.toMatchObject( { valid: false } );
	} );
} );
