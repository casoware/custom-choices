import { afterEach, describe, expect, it, vi } from 'vitest';

import {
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
			new Server( config ).operate( { op: 'add', requestId: 'r' } )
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
			new Server( config ).operate( { op: 'add' } )
		).resolves.toEqual( { done: false, issues } );
		expect( fetch ).toHaveBeenCalledOnce();
	} );

	it.each( [
		[ 'network', new TypeError( 'offline' ) ],
		[ 'network', new Response( '<h1>Bad gateway</h1>', { status: 502 } ) ],
		[ 'limit', reply( 429, {} ) ],
		[ 'login', reply( 403, { code: 'rest_cookie_invalid_nonce' } ) ],
	] )( 'tells %s apart from an answer', async ( reason, response ) => {
		answers( response );
		const quote = new Server( config ).quote(
			selection,
			1,
			'',
			new AbortController().signal
		);

		await expect( quote ).rejects.toEqual(
			new Unavailable( reason as Unavailable[ 'reason' ] )
		);
	} );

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
