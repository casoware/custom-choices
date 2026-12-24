import { describe, expect, test } from 'vitest';
import {
	canRemove,
	NAMESPACE,
	removedBetween,
	rowClass,
	type Cart,
} from '../../assets/src/cart/rows';

const row = (
	groupId: string | null,
	path: string | null,
	quantity = 1,
	removable = true
) => ( {
	key: `${ groupId }-${ path }`,
	name: `${ groupId } ${ path }`,
	quantity,
	extensions: { [ NAMESPACE ]: { groupId, path, removable } },
} );

const cart = ( ...items: Cart[ 'items' ] ): Cart => ( { items } );

const HOST = row( 'a', 'host', 2 );
const LENGTH = row( 'a', 'length', 2, false );
const OFFER = row( 'a', 'offer' );
const OTHER = row( 'b', 'host' );
const ORDINARY = row( null, null );

describe( 'a row', () => {
	test( 'looks like its place in the group', () => {
		expect( rowClass( '', HOST.extensions ) ).toBe( 'cwchoice-host' );
		expect( rowClass( 'theirs', OFFER.extensions ) ).toBe(
			'theirs cwchoice-part'
		);
	} );

	test( 'without a group is left alone', () => {
		// PHP writes an empty object as a list.
		for ( const extensions of [
			ORDINARY.extensions,
			{},
			{ [ NAMESPACE ]: [] },
		] ) {
			expect( rowClass( 'theirs', extensions ) ).toBe( 'theirs' );
			expect( canRemove( true, extensions ) ).toBe( true );
			expect( canRemove( false, extensions ) ).toBe( false );
		}
	} );

	test( 'goes alone when the shop says so and nobody objects', () => {
		expect( canRemove( true, OFFER.extensions ) ).toBe( true );
		expect( canRemove( false, OFFER.extensions ) ).toBe( false );
		expect( canRemove( true, LENGTH.extensions ) ).toBe( false );
	} );
} );

describe( 'what can come back', () => {
	const before = cart( ORDINARY, HOST, LENGTH, OFFER, OTHER );

	test( 'a group that is gone, by the name of its main product', () => {
		expect( removedBetween( before, cart( ORDINARY, OTHER ) ) ).toEqual( {
			group: 'a',
			name: 'a host',
		} );
	} );

	test( 'a product that was chosen in a group', () => {
		expect(
			removedBetween( before, cart( ORDINARY, HOST, LENGTH, OTHER ) )
		).toEqual( { group: 'a', name: 'a offer' } );
	} );

	test( 'not a product that another quantity leaves out', () => {
		const one = row( 'a', 'host', 1 );
		expect(
			removedBetween( before, cart( ORDINARY, one, LENGTH, OTHER ) )
		).toBeNull();
	} );

	test( 'not an ordinary row, a new one, or a group without its main product', () => {
		expect(
			removedBetween( before, cart( HOST, LENGTH, OFFER, OTHER ) )
		).toBeNull();
		expect( removedBetween( cart( OTHER ), before ) ).toBeNull();
		expect(
			removedBetween( cart( LENGTH, OTHER ), cart( OTHER ) )
		).toBeNull();
	} );
} );
