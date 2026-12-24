import type { JsonObject } from './json';

/** What undo and redo go through. */
export interface Content {
	title: string;
	document: JsonObject;
}

export interface History {
	present: Content;
	past: Content[];
	future: Content[];
	/** The text field whose last change can still grow into the same step. */
	typing: { field: string; at: number } | null;
}

export type HistoryAction =
	| {
			type: 'edit';
			content: Content;
			/** Milliseconds, any clock that only goes up. */
			at: number;
			/** Names the text field while somebody types; other edits are a step of their own. */
			field?: string | undefined;
	  }
	| { type: 'undo' }
	| { type: 'redo' }
	| { type: 'reset'; content: Content };

const MAX_STEPS = 200;

/** A pause that ends a step of typing. */
const PAUSE = 1500;

export const historyOf = ( content: Content ): History => ( {
	present: content,
	past: [],
	future: [],
	typing: null,
} );

export function reduceHistory(
	history: History,
	action: HistoryAction
): History {
	const { present, past, future, typing } = history;

	switch ( action.type ) {
		case 'edit': {
			if (
				action.content.title === present.title &&
				action.content.document === present.document
			) {
				return history;
			}

			const joins =
				action.field !== undefined &&
				typing?.field === action.field &&
				action.at - typing.at < PAUSE;

			return {
				present: action.content,
				past: joins ? past : [ ...past, present ].slice( -MAX_STEPS ),
				future: [],
				typing:
					action.field === undefined
						? null
						: { field: action.field, at: action.at },
			};
		}

		case 'undo': {
			const last = past.at( -1 );

			return last
				? {
						present: last,
						past: past.slice( 0, -1 ),
						future: [ present, ...future ],
						typing: null,
					}
				: history;
		}

		case 'redo': {
			const [ next, ...rest ] = future;

			return next
				? {
						present: next,
						past: [ ...past, present ],
						future: rest,
						typing: null,
					}
				: history;
		}

		case 'reset':
			return historyOf( action.content );
	}
}
