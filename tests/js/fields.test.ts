import { describe, expect, it } from 'vitest';

import { toSelection } from '../../assets/src/configurator/fields';
import cases from './form-fields.json';

// tests/unit/SubmissionTest.php runs the same cases for the form without JavaScript.
describe( 'toSelection', () => {
	it.each( cases )( '$title', ( { fields, format, selection } ) => {
		expect(
			JSON.parse(
				JSON.stringify(
					toSelection( fields as [ string, string ][], format )
				)
			)
		).toEqual( selection );
	} );

	it( 'does not touch the prototype of objects', () => {
		toSelection( [
			[ 'cwchoice[__proto__][polluted]', '1' ],
			[ '__proto__[polluted]', '1' ],
		] );

		expect( ( {} as Record< string, unknown > ).polluted ).toBeUndefined();
	} );
} );
