import { describe, expect, it } from 'vitest';

import { RequestId } from '../../assets/src/configurator/request';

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
