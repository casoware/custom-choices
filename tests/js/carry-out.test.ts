import apiFetch from '@wordpress/api-fetch';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Change, Definition } from '../../assets/src/editor/session/api';
import { carryOut } from '../../assets/src/editor/session/carry-out';

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

const server = vi.mocked(
	apiFetch as ( options: object ) => Promise< unknown >
);

const definition = ( changes: Partial< Definition > = {} ) =>
	( {
		key: 'a',
		status: 'draft',
		lockVersion: 4,
		publishedRevision: null,
		hasChanges: true,
		...changes,
	} ) as Definition;

const published = definition( {
	status: 'published',
	lockVersion: 5,
	publishedRevision: 1,
	hasChanges: false,
} );

const unfinished = ( checked: number ) => ( {
	message: '',
	checked,
	total: 300,
	issues: [],
	problems: [],
} );

const refusal = ( code: string, status?: number ) => ( {
	code,
	message: code,
	...( status ? { data: { status } } : {} ),
} );

const nobody = () => refusal( 'fetch_error' );
const stale = () => refusal( 'cwchoice_stale_revision', 409 );

/**
 * Carry a change out against a server that gives these answers, errors included, one after the other.
 *
 * @param answers
 * @param change
 * @param seen
 */
function open(
	answers: ( object | ( () => object ) )[],
	change: Change = 'publish',
	seen = definition()
) {
	const waiting = new AbortController();
	const seenProgress: number[] = [];
	const onRetry = vi.fn();
	answers.forEach( ( answer ) => {
		if ( typeof answer === 'function' ) {
			server.mockRejectedValueOnce( answer() );
		} else {
			server.mockResolvedValueOnce( answer );
		}
	} );
	const result = carryOut( seen, change, 0, {
		signal: waiting.signal,
		onRetry,
		onProgress: ( { checked } ) => seenProgress.push( checked ),
	} );
	const end = result.then(
		( now ) => now,
		( error: { code: string } ) => error.code
	);

	return { end, waiting, seenProgress, onRetry };
}

describe( 'carryOut', () => {
	beforeEach( () => {
		vi.useFakeTimers();
	} );
	afterEach( () => {
		vi.useRealTimers();
		server.mockReset();
	} );

	it( 'sends the same request until the change is carried out', async () => {
		const { end, seenProgress } = open( [
			unfinished( 100 ),
			unfinished( 200 ),
			published,
		] );

		expect( await end ).toBe( published );
		expect( seenProgress ).toEqual( [ 100, 200 ] );
		const [ first, ...others ] = server.mock.calls;
		expect( others ).toEqual( [ first, first ] );
	} );

	it( 'repeats a request that failed, and starts counting anew after each answer', async () => {
		const { end, onRetry } = open( [
			nobody,
			() => refusal( 'internal_server_error', 502 ),
			unfinished( 100 ),
			nobody,
			nobody,
			nobody,
			published,
		] );
		await vi.runAllTimersAsync();

		expect( await end ).toBe( published );
		expect( onRetry ).toHaveBeenCalledTimes( 5 );
	} );

	it( 'gives up when no answer comes, and when it is refused', async () => {
		const lost = open( [ nobody, nobody, nobody, nobody, definition() ] );
		await vi.runAllTimersAsync();
		expect( await lost.end ).toBe( 'fetch_error' );

		server.mockReset();
		const refused = open( [
			unfinished( 100 ),
			() => refusal( 'cwchoice_invalid', 422 ),
		] );
		expect( await refused.end ).toBe( 'cwchoice_invalid' );
		expect( server ).toHaveBeenCalledTimes( 2 );
	} );

	it.each( [
		[ 'publish' as const, definition(), published ],
		[
			'resume' as const,
			definition( { status: 'paused', publishedRevision: 1 } ),
			published,
		],
		[
			'pause' as const,
			definition( { status: 'published', publishedRevision: 1 } ),
			definition( { status: 'paused', lockVersion: 5 } ),
		],
	] )(
		'knows its own %s although the last answer got lost',
		async ( change, seen, now ) => {
			const { end } = open( [ nobody, stale, now ], change, seen );
			await vi.runAllTimersAsync();

			expect( await end ).toBe( now );
		}
	);

	it.each( [
		[ 'somebody has changed more', { ...published, lockVersion: 6 } ],
		[ 'somebody has only saved', definition( { lockVersion: 5 } ) ],
		[
			'another draft is in force',
			{ ...published, hasChanges: true } as Definition,
		],
	] )( 'takes nothing for its own when %s', async ( _, now ) => {
		const { end } = open( [ nobody, stale, now ] );
		await vi.runAllTimersAsync();

		expect( await end ).toBe( 'cwchoice_stale_revision' );
	} );

	it( 'does not ask who was faster when every answer has come', async () => {
		const { end } = open( [ unfinished( 100 ), stale ] );

		expect( await end ).toBe( 'cwchoice_stale_revision' );
		expect( server ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'stops after the answer that is on its way, whatever that says', async () => {
		const stopped = open( [ unfinished( 100 ), published ] );
		stopped.waiting.abort();
		expect( await stopped.end ).toBeNull();
		expect( server ).toHaveBeenCalledTimes( 1 );

		server.mockReset();
		const tooLate = open( [ published ] );
		tooLate.waiting.abort();
		expect( await tooLate.end ).toBe( published );
	} );

	it( 'does not wait for the pause when somebody stops it', async () => {
		const { end, waiting } = open( [ nobody, definition() ] );
		await vi.advanceTimersByTimeAsync( 10 );
		waiting.abort();

		expect( await end ).toBe( 'fetch_error' );
		expect( server ).toHaveBeenCalledTimes( 2 );
	} );
} );
