import { type Json, type JsonObject, withMembers } from '../model/json';

/** A part of the document with a way to change it. */
export interface PartProps {
	value: JsonObject;
	/** Names the text field in `typing` while somebody types. */
	onChange: ( value: JsonObject, typing?: string ) => void;
	/** Of the part in the document. */
	path: string;
}

/**
 * Handlers for the fields of a part.
 *
 * @param part
 * @param part.value
 * @param part.onChange
 * @param part.path
 */
export const setters = ( { value, onChange, path }: PartProps ) => ( {
	/**
	 * For what somebody types. An empty text or number is left out.
	 *
	 * @param key Of the property.
	 */
	typed: ( key: string ) => ( next: Json | undefined ) =>
		onChange(
			withMembers( value, { [ key ]: next === '' ? undefined : next } ),
			`${ path }/${ key }`
		),
	/**
	 * For what somebody chooses.
	 *
	 * @param key Of the property.
	 */
	chosen: ( key: string ) => ( next: Json | undefined ) =>
		onChange(
			withMembers( value, { [ key ]: next === '' ? undefined : next } )
		),
} );
