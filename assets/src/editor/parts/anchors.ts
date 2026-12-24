import {
	createContext,
	useContext,
	useEffect,
	useId,
	useLayoutEffect,
	useSyncExternalStore,
} from '@wordpress/element';
import { fieldOf } from '../model/issues';
import type { Issue } from '../session/api';

/** Which parts of the document have a field on the screen, so that every issue finds the nearest one. */
export class Anchors {
	private readonly elements = new Map< string, string >();
	private readonly wrong = new Set< string >();
	private readonly listeners = new Set< () => void >();
	private issues: Issue[] = [];
	private version = 0;

	readonly subscribe = ( listener: () => void ) => {
		this.listeners.add( listener );
		return () => {
			this.listeners.delete( listener );
		};
	};

	readonly read = () => this.version;

	/**
	 * @param issues That are about the document as it is now.
	 */
	show( issues: Issue[] ): void {
		if ( issues !== this.issues ) {
			this.issues = issues;
			this.changed();
		}
	}

	add( path: string, element: string ): () => void {
		this.elements.set( path, element );
		this.changed();

		return () => {
			if ( this.elements.get( path ) === element ) {
				this.elements.delete( path );
				this.changed();
			}
		};
	}

	/**
	 * Remember that a field shows text that is not in the document, because it cannot be read.
	 *
	 * @param element ID of the field.
	 * @param isWrong Whether it does.
	 */
	mark( element: string, isWrong: boolean ): void {
		if ( isWrong !== this.wrong.has( element ) ) {
			if ( isWrong ) {
				this.wrong.add( element );
			} else {
				this.wrong.delete( element );
			}

			this.changed();
		}
	}

	get hasWrongText(): boolean {
		return this.wrong.size > 0;
	}

	at( path: string ): Issue[] {
		return this.issues.filter(
			( issue ) => fieldOf( issue.path, this.elements.keys() ) === path
		);
	}

	/**
	 * Move the focus to the field that an issue is about.
	 *
	 * @param path Of the issue.
	 */
	focus( path: string ): boolean {
		const field = fieldOf( path, this.elements.keys() );
		const element = document.getElementById(
			this.elements.get( field ?? '' ) ?? ''
		);
		element?.focus();
		element?.scrollIntoView( { block: 'center' } );
		return element !== null;
	}

	private changed(): void {
		this.version++;
		this.listeners.forEach( ( listener ) => listener() );
	}
}

export const AnchorContext = createContext( new Anchors() );

export const useAnchors = (): Anchors => {
	const anchors = useContext( AnchorContext );
	useSyncExternalStore( anchors.subscribe, anchors.read );
	return anchors;
};

/**
 * Make an element the place for the issues of a part of the document.
 *
 * @param path Of the part; undefined for something that is not in the document.
 */
export function useAnchor( path: string | undefined ): {
	id: string;
	issues: Issue[];
} {
	const anchors = useAnchors();
	const id = useId();

	useLayoutEffect(
		() => ( path === undefined ? undefined : anchors.add( path, id ) ),
		[ anchors, path, id ]
	);

	return { id, issues: path === undefined ? [] : anchors.at( path ) };
}

/**
 * Keep the definition from being published while a field shows what is not in the document.
 *
 * @param id      Of the field.
 * @param isWrong Whether it does.
 */
export function useWrongText( id: string, isWrong: boolean ): void {
	const anchors = useContext( AnchorContext );

	useEffect( () => {
		anchors.mark( id, isWrong );
		return () => anchors.mark( id, false );
	}, [ anchors, id, isWrong ] );
}
