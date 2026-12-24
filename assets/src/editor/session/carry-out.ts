import {
	type Change,
	type Definition,
	type DefinitionHead,
	type Unfinished,
	changeStatus,
	publishDefinition,
	readDefinition,
	resumeDefinition,
	rollbackDefinition,
} from './api';
import { ApiError } from './error';
import { insist, isUnanswered, type Patience } from './insist';

/** Whoever waits for a change. */
export interface Waiting extends Patience {
	/** The server has checked some of the products. */
	onProgress?: ( progress: Unfinished ) => void;
}

const isUnfinished = (
	answer: Definition | Unfinished
): answer is Unfinished => 'checked' in answer;

/**
 * Change what is in force. When there are many products to check, that takes several requests, until the server has
 * carried it out or refused it.
 *
 * @param  seen     The definition as the author knows it.
 * @param  change
 * @param  revision For a rollback.
 * @param  waiting
 * @return The definition afterwards, or null when nobody waited for it and nothing has changed.
 * @throws {ApiError} When it is refused, or when no answer comes.
 */
export async function carryOut(
	seen: DefinitionHead,
	change: Change,
	revision: number,
	waiting: Waiting
): Promise< Definition | null > {
	let isLost = false;

	const send = async () => {
		try {
			return await request( seen, change, revision );
		} catch ( error ) {
			isLost ||= isUnanswered( error );
			throw error;
		}
	};

	try {
		while ( ! waiting.signal.aborted ) {
			const answer = await insist( send, waiting );

			if ( ! isUnfinished( answer ) ) {
				return answer;
			}

			waiting.onProgress?.( answer );
		}
	} catch ( error ) {
		// The answer that got lost can have been the last one.
		if (
			! isLost ||
			! ( error instanceof ApiError ) ||
			! ( error.isStale || isUnanswered( error ) )
		) {
			throw error;
		}

		const now = await readDefinition( seen.key ).catch( () => null );

		if ( now && isCarriedOut( seen, change, now ) ) {
			return now;
		}

		throw error;
	}

	return null;
}

function request(
	{ key, lockVersion, publishedRevision }: DefinitionHead,
	change: Change,
	revision: number
): Promise< Definition | Unfinished > {
	switch ( change ) {
		case 'publish':
			return publishDefinition( key, lockVersion, publishedRevision );
		case 'rollback':
			return rollbackDefinition(
				key,
				lockVersion,
				publishedRevision,
				revision
			);
		case 'pause':
			return changeStatus( key, 'paused', lockVersion );
		case 'resume':
			return resumeDefinition( key, lockVersion );
		default:
			return changeStatus( key, 'trashed', lockVersion );
	}
}

/**
 * Whether the definition is as the change leaves it, with nothing before or after it.
 *
 * @param seen
 * @param change
 * @param now
 */
function isCarriedOut(
	seen: DefinitionHead,
	change: Change,
	now: Definition
): boolean {
	if ( now.lockVersion !== seen.lockVersion + 1 ) {
		return false;
	}

	switch ( change ) {
		case 'publish':
			return (
				now.status === 'published' &&
				now.publishedRevision !== seen.publishedRevision &&
				! now.hasChanges
			);
		case 'rollback':
			return (
				now.status === 'published' &&
				now.publishedRevision !== seen.publishedRevision
			);
		case 'resume':
			return (
				now.status === 'published' &&
				now.publishedRevision === seen.publishedRevision
			);
		case 'pause':
			return now.status === 'paused';
		default:
			return now.status === 'trashed';
	}
}
