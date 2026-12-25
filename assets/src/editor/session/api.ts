import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { ApiError } from './error';

const ROOT = 'casoware-custom-choices/v1/definitions';

export type Status = 'draft' | 'published' | 'paused' | 'trashed';
export type Ability =
	'publish' | 'pause' | 'resume' | 'trash' | 'restore' | 'rollback';

export interface Person {
	id: number;
	name: string;
}

export interface DefinitionHead {
	key: string;
	title: string;
	preset: string;
	status: Status;
	priority: number;
	publishedRevision: number | null;
	lockVersion: number;
	owner: Person;
	createdAt: string;
	updatedAt: string;
	hasChanges: boolean;
	/** What in the database cannot be read any more. */
	damaged: ( 'draft' | 'published' )[];
	can: Record< Ability, boolean >;
}

export interface Definition extends DefinitionHead {
	/** The draft, as JSON. */
	document: string;
}

export interface TargetName {
	name: string;
}

export interface ListItem extends DefinitionHead {
	targets: TargetName[];
	exclusions: number;
	attachments: { count: number; more: boolean };
	lastChangeBy: string;
}

export interface ListAnswer {
	items: ListItem[];
	total: number;
	pages: number;
	counts: Record< Status, number >;
}

export interface Issue {
	error: string;
	path: string;
	message: string;
}

/** Why a product keeps a definition from being published. */
export interface Problem extends Issue {
	productId: number;
	name: string;
	editUrl: string;
}

/** What taxes and coupons do with the definition. It can be published all the same. */
export interface Warning {
	code: string;
	message: string;
}

export interface Validation {
	valid: boolean;
	issues: Issue[];
	problems: Problem[];
	warnings: Warning[];
	next: number | null;
	/** Products that have been looked at, with the parts before. */
	checked: number;
	total: number;
}

/** A change is neither carried out nor refused yet. The same request goes on with it. */
export interface Unfinished {
	checked: number;
	total: number;
	issues: Issue[];
	problems: Problem[];
}

export type Change = 'publish' | 'pause' | 'trash' | 'rollback' | 'resume';

export interface PriceChange {
	path: string;
	name: string;
	change: 'added' | 'removed' | 'changed';
	beforeText: string | null;
	afterText: string | null;
}

export interface ImpactRow {
	productId: number;
	variationId: number | null;
	name: string;
	change: 'added' | 'removed' | 'kept' | 'other';
	prices: PriceChange[];
	issues: ( Issue & { message?: string } )[];
	/** What happens to the sale when no choices are left. */
	sale: 'on_hold' | 'without_parts' | null;
}

export interface ImpactPage {
	rows: ImpactRow[];
	counts: Record<
		| 'hosts'
		| 'added'
		| 'removed'
		| 'kept'
		| 'other'
		| 'repriced'
		| 'blocked'
		| 'onHold'
		| 'withoutParts',
		number
	>;
	next: number | null;
	basis: string;
	missing: number[];
}

export interface Revision {
	revision: number;
	author: Person;
	createdAt: string;
	contentHash: string;
	isPublished: boolean;
}

export interface RevisionDocument {
	revision: number;
	document: string;
	damaged: boolean;
}

interface RawError {
	name?: string;
	code?: string | number;
	message?: string;
	data?: { status?: number } | null;
	issues?: Issue[];
	problems?: Problem[];
}

export async function request< T >(
	path: string,
	data?: unknown,
	options: { method?: string; signal?: AbortSignal } = {}
): Promise< T > {
	try {
		return await apiFetch< T >( {
			path,
			method: options.method ?? ( data === undefined ? 'GET' : 'POST' ),
			...( data === undefined ? {} : { data } ),
			...( options.signal ? { signal: options.signal } : {} ),
		} );
	} catch ( error ) {
		const raw = error as RawError;

		if ( raw.name === 'AbortError' ) {
			throw error;
		}

		throw new ApiError(
			String( raw.code ?? '' ),
			raw.message ||
				__( 'The server did not answer.', 'casoware-custom-choices' ),
			raw.data?.status ?? null,
			raw.issues ?? [],
			raw.problems ?? []
		);
	}
}

export const queryOf = (
	query: Record< string, string | number | undefined >
): string => {
	const params = new URLSearchParams();

	for ( const [ name, value ] of Object.entries( query ) ) {
		if ( value !== undefined && value !== '' ) {
			params.set( name, String( value ) );
		}
	}

	return params.size > 0 ? `?${ params }` : '';
};

const at = ( key: string, route = '' ) =>
	`${ ROOT }/${ encodeURIComponent( key ) }${ route }`;

export const listDefinitions = (
	query: Record< string, string | number | undefined >,
	signal?: AbortSignal
) =>
	request< ListAnswer >(
		ROOT + queryOf( query ),
		undefined,
		signal ? { signal } : {}
	);

export const readDefinition = ( key: string ) =>
	request< Definition >( at( key ) );

export const createDefinition = ( title: string, document: string ) =>
	request< Definition >( ROOT, { title, document } );

export const saveDefinition = (
	key: string,
	title: string,
	document: string,
	lockVersion: number
) =>
	request< Definition >(
		at( key ),
		{ title, document, lockVersion },
		{ method: 'PUT' }
	);

export const cloneDefinition = ( key: string, title: string ) =>
	request< Definition >( at( key, '/clone' ), { title } );

export const changeStatus = (
	key: string,
	to: 'paused' | 'trashed' | 'restored',
	lockVersion: number
) => request< Definition >( at( key, '/status' ), { to, lockVersion } );

export const resumeDefinition = ( key: string, lockVersion: number ) =>
	request< Definition | Unfinished >( at( key, '/status' ), {
		to: 'published',
		lockVersion,
	} );

export const validateDefinition = (
	key: string,
	document: string,
	cursor?: number
) =>
	request< Validation >( at( key, '/validate' ), {
		document,
		...( cursor === undefined ? {} : { cursor } ),
	} );

export const readImpact = (
	key: string,
	change: Change,
	more: { revision?: number; cursor?: number; basis?: string } = {}
) => request< ImpactPage >( at( key, '/impact' ), { change, ...more } );

export const publishDefinition = (
	key: string,
	lockVersion: number,
	expectedRevision: number | null
) =>
	request< Definition | Unfinished >( at( key, '/publish' ), {
		lockVersion,
		expectedRevision,
	} );

export const rollbackDefinition = (
	key: string,
	lockVersion: number,
	expectedRevision: number | null,
	toRevision: number
) =>
	request< Definition | Unfinished >( at( key, '/rollback' ), {
		lockVersion,
		expectedRevision,
		toRevision,
	} );

export const listRevisions = ( key: string ) =>
	request< { items: Revision[] } >( at( key, '/revisions' ) );

export const readRevision = ( key: string, revision: number ) =>
	request< RevisionDocument >( at( key, `/revisions/${ revision }` ) );

export const previewDefinition = < T >(
	key: string,
	body: Record< string, unknown >,
	signal: AbortSignal
) => request< T >( at( key, '/preview' ), body, { signal } );
