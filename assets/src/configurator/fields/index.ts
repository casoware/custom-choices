import { PLAIN, readNumber, type NumberFormat } from './numbers';

/** What a shopper chose, as the server reads it. */
export interface Selection {
	hostId?: unknown;
	variationId?: unknown;
	quantity: unknown;
	definitionRevision?: unknown;
	answers: Record< string, unknown >;
	choices: unknown[];
	[ key: string ]: unknown;
}

type Value = Tree | string | string[] | undefined;
type Tree = { [ key: string ]: Value };

/**
 * The fields of the form as a selection. It decides nothing: whatever it does not know goes into the selection as it
 * came, for the server to refuse. src/Storefront/Submission.php does the same for a form without JavaScript and
 * describes the fields.
 *
 * @param entries Names and values in document order, as in FormData.
 * @param format  In which the shop writes numbers.
 */
export function toSelection(
	entries: Iterable< [ string, unknown ] >,
	format: NumberFormat = PLAIN
): Selection {
	const fields: Tree = Object.create( null );

	for ( const [ name, value ] of entries ) {
		if ( typeof value === 'string' ) {
			insert( fields, name, value );
		}
	}

	const { toggles, numbers, answers, bindingAttributes, choices, ...given } =
		map( fields.cwchoice );
	const selection: Selection = {
		...given,
		quantity: integer( fields.quantity || '1' ),
		answers: toAnswers( { answers, toggles, numbers }, format ),
		choices: [],
	};
	const host: Record< string, unknown > = {};

	for ( const [ name, value ] of Object.entries( fields ) ) {
		if ( name.startsWith( 'attribute_' ) && value !== '' ) {
			host[ name.slice( 'attribute_'.length ) ] = value;
		}
	}

	if ( 'hostId' in selection ) {
		selection.hostId = integer( selection.hostId );
	}

	if ( fields.variation_id && fields.variation_id !== '0' ) {
		selection.variationId = integer( fields.variation_id );
	}

	if ( ! isEmpty( host ) ) {
		selection.attributes = host;
	}

	const attributes = Object.entries( map( bindingAttributes ) )
		.map( ( [ path, values ] ) => [ path, filled( values ) ] as const )
		.filter( ( [ , values ] ) => ! isEmpty( values ) );

	if ( attributes.length > 0 ) {
		selection.bindingAttributes = Object.fromEntries( attributes );
	}

	for ( const [ path, choice ] of Object.entries( map( choices ) ) ) {
		if ( typeof choice !== 'object' || Array.isArray( choice ) ) {
			selection.choices.push( choice );
		} else if ( choice.product ) {
			selection.choices.push( toChoice( path, choice, format ) );
		}
	}

	return selection;
}

function toChoice(
	path: string,
	given: Tree,
	format: NumberFormat
): Record< string, unknown > {
	const {
		product,
		units,
		attributes,
		independent,
		answers: answered,
		toggles,
		numbers,
		...rest
	} = given;
	const key = typeof product === 'string' ? product : 'none';
	const [ productId, variationId ] = key.split( /:(.*)/s );
	const chosen = filled( map( attributes )[ key ] ?? {} );
	const answers = toAnswers(
		{ answers: answered, toggles, numbers },
		format
	);

	return {
		path,
		productId: integer( productId ),
		...( variationId === undefined
			? {}
			: { variationId: integer( variationId ) } ),
		units: integer( units ?? '1' ),
		...( isEmpty( chosen ) ? {} : { attributes: chosen } ),
		...( independent === undefined
			? {}
			: { independent: boolean( independent ) } ),
		...( isEmpty( answers ) ? {} : { answers } ),
		...rest,
	};
}

function toAnswers(
	{ answers, toggles, numbers }: Tree,
	format: NumberFormat
): Record< string, unknown > {
	const result: Record< string, unknown > = {};

	for ( const [ node, value ] of Object.entries(
		filled( map( answers ) )
	) ) {
		result[ node ] = value;
	}

	for ( const [ node, value ] of Object.entries( map( toggles ) ) ) {
		result[ node ] ??= boolean( value );
	}

	for ( const [ node, value ] of Object.entries( map( numbers ) ) ) {
		const number =
			typeof value === 'string' ? readNumber( value, format ) : value;

		if ( number !== '' ) {
			result[ node ] ??= number;
		}
	}

	return result;
}

/**
 * Put a field into the tree that its name describes: `a[b][c]`, or `a[b][]` for one more value in a list.
 *
 * @param tree  Changed.
 * @param name  Of the field.
 * @param value Of the field.
 */
function insert( tree: Tree, name: string, value: string ): void {
	const [ first = '' ] = name.split( '[', 1 );
	const keys = [ first ];

	for ( const [ , key = '' ] of name.matchAll( /\[([^\]]*)\]/g ) ) {
		keys.push( key );
	}

	const isList = keys.at( -1 ) === '' && keys.length > 1;
	const last = ( isList ? keys.at( -2 ) : keys.at( -1 ) ) ?? '';
	let place = tree;

	for ( const key of keys.slice( 0, isList ? -2 : -1 ) ) {
		const next = place[ key ];
		place =
			typeof next === 'object' && ! Array.isArray( next )
				? next
				: ( place[ key ] = Object.create( null ) as Tree );
	}

	const list = place[ last ];
	place[ last ] = isList
		? [ ...( Array.isArray( list ) ? list : [] ), value ]
		: value;
}

function map( value: Value ): Tree {
	if ( typeof value === 'object' && ! Array.isArray( value ) ) {
		return value;
	}

	return value === undefined ? {} : { value };
}

/**
 * Without what was left empty.
 *
 * @param values One level of fields.
 */
function filled( values: Value ): Tree {
	return Object.fromEntries(
		Object.entries( map( values ) ).filter(
			( [ , value ] ) => value !== ''
		)
	);
}

function isEmpty( value: object ): boolean {
	return Object.keys( value ).length === 0;
}

function boolean( value: unknown ): unknown {
	return value === '1' || value === '0' ? value === '1' : value;
}

function integer( value: unknown ): unknown {
	return typeof value === 'string' && /^(0|[1-9][0-9]{0,14})$/.test( value )
		? Number( value )
		: value;
}
