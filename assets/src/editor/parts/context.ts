import {
	createContext,
	useContext,
	useEffect,
	useSyncExternalStore,
} from '@wordpress/element';
import type { Glossary } from '../model/describe';
import type { Place } from '../model/issues';
import type { JsonObject } from '../model/json';
import type { Warning } from '../session/api';
import type { EditorSession } from '../session/session';
import type { Catalog } from '../session/catalog';

export interface Editor {
	session: EditorSession;
	/** The document as it is now. */
	document: JsonObject;
	/**
	 * Change the document.
	 *
	 * @param change Gets the present one.
	 * @param typing Names the text field while somebody types.
	 */
	edit: (
		change: ( document: JsonObject ) => JsonObject,
		typing?: string
	) => void;
	place: Place;
	go: ( place: Place ) => void;
	/** Open the place of a part of the document and move the focus there. */
	lead: ( path: string ) => void;
	/** Say something to people who do not see the screen. */
	announce: ( text: string ) => void;
	catalog: Catalog;
	/** Of the last check. They keep nothing from being published. */
	warnings: readonly Warning[];
	words: Glossary;
}

export const EditorContext = createContext< Editor | null >( null );

export function useEditor(): Editor {
	const editor = useContext( EditorContext );

	if ( ! editor ) {
		throw new Error( 'Outside of the editor.' );
	}

	return editor;
}

export const CatalogContext = createContext< Catalog | null >( null );

/** The products and terms that are known so far. The component is drawn again when more are. */
export function useCatalog(): Catalog {
	const catalog = useContext( CatalogContext );

	if ( ! catalog ) {
		throw new Error( 'Outside of the screen.' );
	}

	useSyncExternalStore( catalog.subscribe, catalog.read );
	return catalog;
}

/**
 * Do something when the component appears, and when a value changes.
 *
 * @param key    Compared with the one before.
 * @param effect Can return what ends it.
 */
export function useOnChange(
	key: string | number,
	effect: () => void | ( () => void )
): void {
	// eslint-disable-next-line react-hooks/exhaustive-deps -- That is what the key is for.
	useEffect( effect, [ key ] );
}
