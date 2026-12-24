import { describe, expect, it } from 'vitest';

import { OpenRequest, RequestId } from '../../assets/src/configurator/request';

const wish = {
	op: 'add',
	selection: 'long',
	quoteFingerprint: 'price',
} as const;

describe( 'OpenRequest', () => {
	it( 'repeats an operation as it was while the choices are the same', () => {
		const request = new OpenRequest();
		const first = request.for( wish );

		expect( first ).toEqual( {
			...wish,
			requestId: expect.stringMatching( /^[0-9a-f]{32}$/ ),
		} );

		// The page can have asked for the price again in the meantime. The first attempt may be done with the old one.
		expect( request.for( { ...wish, quoteFingerprint: 'new' } ) ).toEqual(
			first
		);
		expect( request.isOpen ).toBe( true );
		expect( request.otherThan( wish ) ).toBeNull();
	} );

	it( 'is another operation with other choices, for another group, and after an answer', () => {
		const request = new OpenRequest();
		const seen = [
			request.for( wish ),
			request.for( { ...wish, selection: 'short' } ),
			request.for( { ...wish, op: 'replace', groupId: 'a' } ),
		];
		request.settle();
		expect( request.isOpen ).toBe( false );
		seen.push( request.for( { ...wish, op: 'replace', groupId: 'a' } ) );

		expect(
			new Set( seen.map( ( { requestId } ) => requestId ) ).size
		).toBe( 4 );
	} );

	it( 'remembers an add that may have arrived when the choices change', () => {
		const request = new OpenRequest();
		const other = { ...wish, selection: 'short' };
		expect( request.otherThan( other ) ).toBeNull();

		const first = request.for( wish );
		expect( request.otherThan( other ) ).toBe( first );
		request.settle();
		expect( request.otherThan( other ) ).toBeNull();
	} );
} );

describe( 'RequestId', () => {
	it( 'repeats the ID for a retry of the same body only', () => {
		const requests = new RequestId();
		const first = requests.for( 'a' );

		expect( first ).toMatch( /^[0-9a-f]{32}$/ );
		expect( requests.for( 'a' ) ).toBe( first );
		expect( requests.for( 'b' ) ).not.toBe( first );
	} );

	it( 'takes a new one once the server has answered', () => {
		const requests = new RequestId();
		const first = requests.for( 'a' );
		requests.settle();

		expect( requests.for( 'a' ) ).not.toBe( first );
	} );
} );
