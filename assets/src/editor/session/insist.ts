import { ApiError } from './error';

/** Milliseconds before each repetition. After the last one the author decides. */
const PAUSES = [ 1000, 3000, 6000 ];

/** Whoever waits for an answer. */
export interface Patience {
	/** Aborted when nobody waits any more. */
	signal: AbortSignal;
	/** The answer did not come, and the request is sent again after a pause. */
	onRetry?: () => void;
}

/**
 * Nobody knows whether the request was carried out.
 *
 * @param error From the request.
 */
export const isUnanswered = ( error: unknown ): error is ApiError =>
	error instanceof ApiError &&
	( error.status === null || error.status >= 500 );

/**
 * Send a request again when no answer comes, because the connection or the server was gone for a moment.
 *
 * @param  task             Sends it. It must do no harm to send it twice.
 * @param  patience
 * @param  patience.signal
 * @param  patience.onRetry
 * @throws {unknown} What the last request has thrown. A refusal is an answer.
 */
export async function insist< T >(
	task: () => Promise< T >,
	{ signal, onRetry }: Patience
): Promise< T > {
	for ( const pause of PAUSES ) {
		try {
			return await task();
		} catch ( error ) {
			if ( ! isUnanswered( error ) || signal.aborted ) {
				throw error;
			}

			onRetry?.();
			await sleep( pause, signal );

			if ( signal.aborted ) {
				throw error;
			}
		}
	}

	return task();
}

const sleep = ( milliseconds: number, signal: AbortSignal ) =>
	new Promise< void >( ( resolve ) => {
		const done = () => {
			clearTimeout( timer );
			signal.removeEventListener( 'abort', done );
			resolve();
		};
		const timer = setTimeout( done, milliseconds );
		signal.addEventListener( 'abort', done );
	} );
