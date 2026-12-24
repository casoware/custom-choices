import { copyDocument } from '../model/edits';
import {
	type Content,
	type History,
	historyOf,
	reduceHistory,
} from '../model/history';
import { isObject, type JsonObject, parseJson, printJson } from '../model/json';
import type { Definition, Validation } from './api';
import { ApiError } from './error';

export type SaveState =
	| 'saved'
	/** Changes wait for a pause. */
	| 'waiting'
	| 'saving'
	| 'failed'
	/** Somebody else changed the definition. Nothing is saved until the author decides. */
	| 'conflict';

/** The routes that a session needs. */
export interface SessionServer {
	create: ( title: string, document: string ) => Promise< Definition >;
	read: ( key: string ) => Promise< Definition >;
	save: (
		key: string,
		title: string,
		document: string,
		lockVersion: number
	) => Promise< Definition >;
	validate: ( key: string, document: string ) => Promise< Validation >;
}

export interface Snapshot {
	history: History;
	/** As the server knows it; null before a new definition is stored. */
	stored: Definition | null;
	save: SaveState;
	/** Why saving failed. */
	error: string;
	/** What is wrong with a document, which can be an older one. */
	checked: { document: JsonObject; result: Validation } | null;
}

const PAUSE = 2000;

/**
 * One definition while it is edited: its history, and one request at a time to the server.
 *
 * Every write names the lock version of the last answer. When it is refused as stale, the local work stays and the
 * author chooses between loadTheirs() and saveAsCopy().
 */
export class EditorSession {
	private snapshot: Snapshot;
	private saved: Content;
	private queue: Promise< unknown > = Promise.resolve();
	private timer: ReturnType< typeof setTimeout > | undefined;
	private readonly listeners = new Set< () => void >();
	/** A write whose answer never came. It can have been carried out. */
	private unanswered: { title: string; document: string } | null = null;

	constructor(
		private readonly server: SessionServer,
		stored: Definition | null,
		content: Content,
		/** False when the content is not what the server has. */
		isSaved = true
	) {
		this.saved = isSaved ? content : { title: '', document: {} };
		this.snapshot = {
			history: historyOf( content ),
			stored,
			save: 'saved',
			error: '',
			checked: null,
		};

		if ( ! isSaved ) {
			this.wait();
		} else if ( stored ) {
			this.check();
		}
	}

	readonly subscribe = ( listener: () => void ) => {
		this.listeners.add( listener );
		return () => {
			this.listeners.delete( listener );
		};
	};

	readonly read = () => this.snapshot;

	get content(): Content {
		return this.snapshot.history.present;
	}

	get isDirty(): boolean {
		const { title, document } = this.content;
		return title !== this.saved.title || document !== this.saved.document;
	}

	/**
	 * Change the content.
	 *
	 * @param change Gets the present content.
	 * @param field  Names the text field while somebody types, so that the letters become one step.
	 */
	readonly edit = (
		change: ( content: Content ) => Content,
		field?: string
	): void => {
		this.update(
			reduceHistory( this.snapshot.history, {
				type: 'edit',
				content: change( this.content ),
				at: performance.now(),
				field,
			} )
		);
	};

	readonly undo = () =>
		this.update( reduceHistory( this.snapshot.history, { type: 'undo' } ) );

	readonly redo = () =>
		this.update( reduceHistory( this.snapshot.history, { type: 'redo' } ) );

	/** Save now. True when the server has everything. */
	readonly flush = (): Promise< boolean > => {
		clearTimeout( this.timer );
		return this.run( () => this.store() );
	};

	/**
	 * Another write, such as publishing, after everything is saved.
	 *
	 * @param  write Gets the definition as the server knows it. Its answer is null when nothing has changed.
	 * @throws {ApiError} When it is refused. A stale one is a conflict, too.
	 */
	async operate(
		write: ( stored: Definition ) => Promise< Definition | null >
	): Promise< Definition | null > {
		return this.run( async () => {
			const { stored } = this.snapshot;

			if ( ! ( await this.store() ) || ! stored ) {
				return null;
			}

			try {
				const next = await write( this.snapshot.stored ?? stored );

				if ( next ) {
					this.set( { stored: next } );
				}

				return next;
			} catch ( error ) {
				if ( error instanceof ApiError && error.isStale ) {
					this.set( { save: 'conflict' } );
				}

				throw error;
			}
		} );
	}

	/**
	 * A question to the server that waits for its turn.
	 *
	 * @param task Asks.
	 */
	readonly ask = < T >( task: () => Promise< T > ): Promise< T > =>
		this.run( task );

	/** Give up the local work for what the server has. */
	readonly loadTheirs = () =>
		this.run( async () => {
			const { stored } = this.snapshot;

			if ( stored ) {
				const theirs = await this.server.read( stored.key );
				this.reset( theirs, contentOf( theirs ) ?? this.content );
			}
		} );

	/**
	 * Store the local work as a definition of its own.
	 *
	 * @param title Of the copy.
	 */
	readonly saveAsCopy = ( title: string ) =>
		this.run( async () => {
			const content = {
				title,
				document: copyDocument( this.content.document ),
			};
			const stored = await this.server.create(
				title,
				printJson( content.document )
			);
			this.reset( stored, content );
		} );

	/** No request starts any more. */
	close(): void {
		clearTimeout( this.timer );
		this.listeners.clear();
	}

	private reset( stored: Definition, content: Content ): void {
		clearTimeout( this.timer );
		this.unanswered = null;
		this.saved = content;
		this.set( {
			history: historyOf( content ),
			stored,
			save: 'saved',
			error: '',
			checked: null,
		} );
		this.check();
	}

	private update( history: History ): void {
		if ( history === this.snapshot.history ) {
			return;
		}

		this.set( { history } );
		this.wait();
	}

	private wait(): void {
		clearTimeout( this.timer );
		const { save } = this.snapshot;

		if ( save === 'conflict' ) {
			return;
		}

		if ( ! this.isDirty && save !== 'saving' ) {
			this.set( { save: 'saved', error: '' } );
			return;
		}

		if ( save !== 'saving' ) {
			this.set( { save: 'waiting', error: '' } );
		}

		this.timer = setTimeout( this.flush, PAUSE );
	}

	private async store(): Promise< boolean > {
		if ( this.snapshot.save === 'conflict' ) {
			return false;
		}

		if ( ! this.isDirty ) {
			return true;
		}

		const { content } = this;
		this.set( { save: 'saving', error: '' } );

		try {
			const stored = await this.write(
				content.title,
				printJson( content.document )
			);
			this.saved = content;
			this.set( { stored, save: this.isDirty ? 'waiting' : 'saved' } );
			this.check();
			return ! this.isDirty;
		} catch ( error ) {
			const isConflict =
				error instanceof ApiError &&
				( error.isStale || error.isDuplicate );
			this.set( {
				save: isConflict ? 'conflict' : 'failed',
				error: error instanceof Error ? error.message : '',
			} );
			return false;
		}
	}

	private async write(
		title: string,
		document: string
	): Promise< Definition > {
		const { stored } = this.snapshot;
		const key = stored?.key ?? String( this.content.document.id ?? '' );

		try {
			const answer = await ( stored
				? this.server.save( key, title, document, stored.lockVersion )
				: this.server.create( title, document ) );
			this.unanswered = null;
			return answer;
		} catch ( error ) {
			if ( ! ( error instanceof ApiError ) ) {
				throw error;
			}

			const lost = this.unanswered;

			if ( lost && ( error.isStale || error.isDuplicate ) ) {
				const theirs = await this.server.read( key );

				if (
					theirs.title === lost.title &&
					theirs.document === lost.document
				) {
					// The lost write was carried out, so nobody else has changed anything.
					this.unanswered = null;
					this.set( { stored: theirs } );
					return title === lost.title && document === lost.document
						? theirs
						: this.write( title, document );
				}
			}

			if ( error.status === null || error.status >= 500 ) {
				this.unanswered = { title, document };
			}

			throw error;
		}
	}

	private check(): void {
		void this.run( async () => {
			const { stored } = this.snapshot;

			// The next save checks again.
			if ( ! stored || this.isDirty || stored.status === 'trashed' ) {
				return;
			}

			const { document } = this.saved;

			try {
				const result = await this.server.validate(
					stored.key,
					printJson( document )
				);
				this.set( { checked: { document, result } } );
			} catch {
				// Publishing checks again and says why it cannot.
				this.set( { checked: null } );
			}
		} );
	}

	private run< T >( task: () => Promise< T > ): Promise< T > {
		const next = this.queue.then( task, task );
		this.queue = next.catch( () => undefined );
		return next;
	}

	private set( changes: Partial< Snapshot > ): void {
		this.snapshot = { ...this.snapshot, ...changes };
		this.listeners.forEach( ( listener ) => listener() );
	}
}

/**
 * The draft of a definition, null when it cannot be read.
 *
 * @param definition From the server.
 */
export function contentOf( definition: Definition ): Content | null {
	return readContent( definition.title, definition.document );
}

export function readContent( title: string, text: string ): Content | null {
	try {
		const document = parseJson( text );
		return isObject( document ) ? { title, document } : null;
	} catch {
		return null;
	}
}
