import { describe, expect, it } from 'vitest';

import { announceReady } from '../../assets/src/configurator/ready';

describe( 'announceReady', () => {
	it( 'emits the versioned ready event on each configurator', () => {
		const elements = [ new EventTarget(), new EventTarget() ];
		const versions: number[] = [];
		for ( const element of elements ) {
			element.addEventListener( 'cwchoice:ready', ( event ) =>
				versions.push( ( event as CustomEvent ).detail.version )
			);
		}

		announceReady( {
			querySelectorAll: () => elements,
		} as unknown as ParentNode );

		expect( versions ).toEqual( [ 1, 1 ] );
	} );
} );
