import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Definition } from '../../assets/src/editor/session/api';
import {
	attributeOf,
	axisOf,
	openAttributes,
	storedAttributes,
} from '../../assets/src/editor/session/attributes';
import { ApiError } from '../../assets/src/editor/session/error';
import {
	EditorSession,
	type SessionServer,
} from '../../assets/src/editor/session/session';

const stored = ( lockVersion: number, title = '', document = '{"id":"a"}' ) =>
	( {
		key: 'a',
		status: 'draft',
		title,
		document,
		lockVersion,
	} ) as Definition;

const refusal = ( code: string, status: number | null ) =>
	new ApiError( code, code, status, [], [] );

const stale = () => refusal( 'cwchoice_stale_revision', 409 );

function open( server: Partial< SessionServer > ) {
	const all = {
		create: vi.fn(),
		read: vi.fn(),
		save: vi.fn(),
		validate: vi.fn( async () => ( {
			valid: true,
			issues: [],
			problems: [],
			next: null,
		} ) ),
		...server,
	};
	const session = new EditorSession( all, stored( 1 ), {
		title: '',
		document: { id: 'a' },
	} );
	const type = ( title: string ) =>
		session.edit( ( content ) => ( { ...content, title } ), 'title' );

	return { session, type, server: all };
}

describe( 'EditorSession', () => {
	beforeEach( () => {
		vi.useFakeTimers();
	} );
	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'saves after a pause and names the lock version of the last answer', async () => {
		let version = 1;
		const save = vi.fn( async ( _: string, title: string ) =>
			stored( ++version, title )
		);
		const { session, type } = open( { save } );

		type( 'a' );
		await vi.advanceTimersByTimeAsync( 1000 );
		type( 'ab' );
		await vi.advanceTimersByTimeAsync( 1500 );
		expect( save ).not.toHaveBeenCalled();
		expect( session.read().save ).toBe( 'waiting' );

		await vi.advanceTimersByTimeAsync( 1000 );
		type( 'abc' );
		await vi.advanceTimersByTimeAsync( 3000 );
		expect( save.mock.calls ).toEqual( [
			[ 'a', 'ab', '{"id":"a"}', 1 ],
			[ 'a', 'abc', '{"id":"a"}', 2 ],
		] );
		expect( session.read().save ).toBe( 'saved' );
	} );

	it( 'has one request at a time and saves what was typed meanwhile', async () => {
		let version = 1;
		let running = 0;
		const save = vi.fn( async ( _: string, title: string ) => {
			expect( ++running ).toBe( 1 );
			await new Promise( ( done ) => setTimeout( done, 5000 ) );
			running--;
			return stored( ++version, title );
		} );
		const { session, type } = open( { save } );

		type( 'a' );
		await vi.advanceTimersByTimeAsync( 2500 );
		type( 'ab' );
		await vi.advanceTimersByTimeAsync( 2500 );
		expect( save ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 15000 );
		expect( save.mock.lastCall ).toEqual( [ 'a', 'ab', '{"id":"a"}', 2 ] );
		expect( session.read().save ).toBe( 'saved' );
	} );

	it( 'keeps the work in a conflict until the author decides', async () => {
		const save = vi.fn( async () => {
			throw stale();
		} );
		const create = vi.fn( async ( title: string, document: string ) => ( {
			...stored( 1, title, document ),
			key: 'copy',
		} ) );
		const { session, type } = open( { save, create } );

		type( 'mine' );
		await vi.advanceTimersByTimeAsync( 3000 );
		expect( session.read().save ).toBe( 'conflict' );
		type( 'mine too' );
		await vi.advanceTimersByTimeAsync( 9000 );
		expect( save ).toHaveBeenCalledTimes( 1 );
		expect( session.content.title ).toBe( 'mine too' );

		await session.saveAsCopy( 'copy of mine' );
		expect( session.content.document.id ).toMatch( /^d_/ );
		expect( session.read() ).toMatchObject( {
			save: 'saved',
			stored: { key: 'copy' },
		} );
	} );

	it( 'loads what the others wrote', async () => {
		const { session, type } = open( {
			save: async () => {
				throw stale();
			},
			read: async () => stored( 7, 'theirs' ),
		} );

		type( 'mine' );
		await session.flush();
		await session.loadTheirs();
		expect( session.content.title ).toBe( 'theirs' );
		expect( session.read().stored?.lockVersion ).toBe( 7 );
	} );

	it( 'recognizes its own write when the answer was lost', async () => {
		const save = vi
			.fn()
			.mockRejectedValueOnce( refusal( 'fetch_error', null ) )
			.mockRejectedValueOnce( stale() )
			.mockImplementation( async ( _, title ) => stored( 3, title ) );
		const { session, type } = open( {
			save,
			read: async () => stored( 2, 'a' ),
		} );

		type( 'a' );
		await session.flush();
		expect( session.read().save ).toBe( 'failed' );
		type( 'ab' );
		expect( await session.flush() ).toBe( true );
		expect( save.mock.lastCall ).toEqual( [ 'a', 'ab', '{"id":"a"}', 2 ] );
	} );

	it( 'saves before another write, and does not write without', async () => {
		const save = vi
			.fn()
			.mockRejectedValueOnce( refusal( 'fetch_error', null ) )
			.mockResolvedValue( stored( 2, 'a' ) );
		const publish = vi.fn( async () => stored( 3, 'a' ) );
		const { session, type } = open( { save } );

		type( 'a' );
		expect( await session.operate( publish ) ).toBeNull();
		expect( publish ).not.toHaveBeenCalled();
		await session.operate( publish );
		expect( publish ).toHaveBeenCalledWith( stored( 2, 'a' ) );
		expect( session.read().stored?.lockVersion ).toBe( 3 );
	} );
} );

describe( 'attributes of a variation', () => {
	it( 'names them as WordPress does', () => {
		// What sanitize_title() makes of the names.
		const names = {
			pa_finish: 'pa_finish',
			'Gift wrap': 'gift-wrap',
			'Größe / cm': 'grose-cm',
			'Farbe & Ton': 'farbe-ton',
			Цвет: '%d1%86%d0%b2%d0%b5%d1%82',
			'  A--b.c ': 'a-b-c',
			'50% off': '50-off',
		};

		for ( const [ name, axis ] of Object.entries( names ) ) {
			expect( axisOf( name ) ).toBe( axis );
			expect( axisOf( axis ) ).toBe( axis );
		}
	} );

	it( 'stores a value for each one, and a question for one that is open', () => {
		const parent = [
			{ id: 1, name: 'Finish', slug: 'pa_finish', variation: true },
			{ id: 0, name: 'Gift wrap', slug: 'Gift wrap', variation: true },
			{ id: 0, name: 'Made in', slug: 'Made in', variation: false },
		].map( attributeOf );
		const variation = [
			{ id: 1, name: 'Finish', slug: 'pa_finish', option: 'Black' },
		].map( attributeOf );

		expect(
			storedAttributes(
				{ pa_finish: 'black' },
				openAttributes( parent, variation ).map( ( { axis } ) => axis )
			)
		).toEqual( { pa_finish: 'black', 'gift-wrap': { ask: true } } );
	} );
} );
