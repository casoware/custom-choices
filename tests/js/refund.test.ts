import { describe, expect, test } from 'vitest';
import { unitsWith } from '../../assets/src/refund/units';

describe( 'parts that come back with the main product', () => {
	test( 'as many as each unit has', () => {
		expect( unitsWith( 1, 3, 2, 6 ) ).toBe( 2 );
		expect( unitsWith( 0, 3, 2, 6 ) ).toBe( 0 );
	} );

	test( 'no more than are left', () => {
		expect( unitsWith( 2, 3, 2, 3 ) ).toBe( 3 );
	} );

	test( 'all that are left with the last unit', () => {
		expect( unitsWith( 1, 1, 1, 2 ) ).toBe( 2 );
	} );

	test( 'none for an entry below zero', () => {
		expect( unitsWith( -1, 3, 2, 6 ) ).toBe( 0 );
	} );
} );
