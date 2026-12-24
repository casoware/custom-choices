import type { Issue, Problem } from './api';

/** An answer that is no success, in one form. */
export class ApiError extends Error {
	constructor(
		readonly code: string,
		message: string,
		/** Null when no server answered. */
		readonly status: number | null,
		readonly issues: Issue[],
		readonly problems: Problem[]
	) {
		super( message );
	}

	/** Somebody else changed the definition. */
	get isStale(): boolean {
		return this.has( 'stale_revision' );
	}

	get isDuplicate(): boolean {
		return this.has( 'duplicate_key' );
	}

	private has( code: string ): boolean {
		return (
			this.code.endsWith( code ) ||
			this.issues.some( ( { error } ) => error === code )
		);
	}
}
