import { newId } from './ids';
import {
	flagAt,
	isObject,
	type Json,
	type JsonObject,
	listAt,
	objectAt,
	objectsAt,
	textAt,
	withMembers,
} from './json';

export const TEXT_TYPES = [ 'text', 'textarea', 'email', 'url' ] as const;
export const NUMBER_TYPES = [ 'number', 'amount' ] as const;
export const SINGLE_TYPES = [ 'select', 'radio', 'swatch' ] as const;
export const MULTIPLE_TYPES = [
	'checkboxes',
	'multiselect',
	'images',
] as const;
export const DISPLAY_TYPES = [
	'section',
	'heading',
	'paragraph',
	'image',
	'html',
	'separator',
] as const;

export type FieldType =
	| ( typeof TEXT_TYPES )[ number ]
	| ( typeof NUMBER_TYPES )[ number ]
	| ( typeof SINGLE_TYPES )[ number ]
	| ( typeof MULTIPLE_TYPES )[ number ]
	| 'toggle';
export type DisplayType = ( typeof DISPLAY_TYPES )[ number ];

/** Kinds that offer products. Rules call both a slot. */
export const PRODUCT_KINDS = [ 'slot', 'box' ] as const;

/** What the editor calls a node: the type of a field or display node, or the kind of one that offers products. */
export type NodeType =
	FieldType | DisplayType | ( typeof PRODUCT_KINDS )[ number ];

export type Family =
	'text' | 'number' | 'choice' | 'toggle' | 'display' | 'slot' | 'box';

const FAMILIES: Record< Family, readonly NodeType[] > = {
	text: TEXT_TYPES,
	number: NUMBER_TYPES,
	choice: [ ...SINGLE_TYPES, ...MULTIPLE_TYPES ],
	toggle: [ 'toggle' ],
	display: DISPLAY_TYPES,
	slot: [ 'slot' ],
	box: [ 'box' ],
};

const isIn = < T extends string >(
	list: readonly T[],
	value: string
): value is T => ( list as readonly string[] ).includes( value );

/**
 * What a node is, null when this screen cannot edit it.
 *
 * @param node Of the document.
 */
export function typeOf( node: JsonObject ): NodeType | null {
	const kind = textAt( node, 'kind' );

	if ( isIn( PRODUCT_KINDS, kind ) ) {
		return node.type === undefined ? kind : null;
	}

	const type = textAt( node, 'type' );
	const family = familyOf( type );

	const isKnown =
		kind === 'display'
			? family === 'display'
			: kind === 'field' &&
				family !== null &&
				family !== 'display' &&
				! offersProducts( type );

	return isKnown ? ( type as NodeType ) : null;
}

export function familyOf( type: string | null ): Family | null {
	const found = ( Object.keys( FAMILIES ) as Family[] ).find( ( family ) =>
		( FAMILIES[ family ] as readonly ( string | null )[] ).includes( type )
	);
	return found ?? null;
}

/**
 * Types that a node can take without losing what it is.
 *
 * @param type Of now.
 */
export const relatives = ( type: NodeType ): readonly NodeType[] =>
	FAMILIES[ familyOf( type ) ?? 'slot' ];

export const isMultiple = ( type: string ) => isIn( MULTIPLE_TYPES, type );
export const isChoice = ( type: string ) => familyOf( type ) === 'choice';

/**
 * Whether an answer is one option at most, so that amounts can be relative to one of them.
 *
 * @param node Of the document.
 */
export const takesOneOption = ( node: JsonObject ): boolean => {
	const type = textAt( node, 'type' );

	return (
		isIn( SINGLE_TYPES, type ) ||
		( type === 'images' &&
			objectAt( node, 'constraints' ).maxSelected === 1 )
	);
};

export const offersProducts = ( type: string | null ) =>
	isIn( PRODUCT_KINDS, type ?? '' );

/**
 * Whether rules can read an answer of it.
 *
 * @param type Null for a node that this screen does not know.
 */
export const takesInput = ( type: NodeType | null ) =>
	type !== null && familyOf( type ) !== 'display';

export function newOption(): JsonObject {
	return { id: newId( 'o' ), label: '', outcome: 'base' };
}

export function newNode( type: NodeType ): JsonObject {
	const id = newId( 'n' );

	if ( type === 'slot' ) {
		return {
			id,
			kind: 'slot',
			required: false,
			source: { products: [] },
			select: { min: 0, max: 1 },
			units: { per: 'group', min: 1, max: 1, step: 1, default: 1 },
			price: { mode: 'catalog' },
			link: 'linked',
			fulfillment: 'loose',
		};
	}

	if ( type === 'box' ) {
		return {
			id,
			kind: 'box',
			required: true,
			source: { products: [] },
			fill: { min: 6, max: 6 },
			price: { mode: 'catalog' },
			fulfillment: 'loose',
		};
	}

	if ( isIn( DISPLAY_TYPES, type ) ) {
		return { id, kind: 'display', type };
	}

	return {
		id,
		kind: 'field',
		type,
		required: false,
		...( isChoice( type ) ? { options: [ newOption() ] } : {} ),
	};
}

/**
 * A node that somebody adds. Products of a kit are counted for each one, so that three kits have three of each part.
 *
 * @param type
 * @param document That gets it.
 */
export function addedNode( type: NodeType, document: JsonObject ): JsonObject {
	const node = newNode( type );

	return type === 'slot' && document.preset === 'kit'
		? withMembers( node, {
				units: withMembers( objectAt( node, 'units' ), {
					per: 'host',
				} ),
			} )
		: node;
}

/**
 * The same node with another type of its family. What the new type does not know goes, which undo brings back.
 *
 * @param node Of the document.
 * @param type One of relatives().
 */
export function withType( node: JsonObject, type: NodeType ): JsonObject {
	const next = withMembers( node, { type } );

	if ( familyOf( type ) === 'display' ) {
		return withMembers( next, { imageId: undefined } );
	}

	if ( ! isChoice( type ) ) {
		return next;
	}

	const now = next.default;
	let fallback: Json | undefined = now;

	if ( isMultiple( type ) && typeof now === 'string' ) {
		fallback = now === '' ? undefined : [ now ];
	} else if ( ! isMultiple( type ) && Array.isArray( now ) ) {
		fallback = typeof now[ 0 ] === 'string' ? now[ 0 ] : undefined;
	}

	return withMembers( next, {
		default: fallback,
		relativeTo: takesOneOption( next ) ? next.relativeTo : undefined,
		constraints: isMultiple( type ) ? next.constraints : undefined,
		options:
			type === 'swatch'
				? next.options
				: listAt( next, 'options' ).map( ( option ) =>
						isObject( option )
							? withMembers( option, { color: undefined } )
							: option
					),
	} );
}

export const PRICE_MODES = [
	'catalog',
	'included',
	'fixed',
	'amountOff',
	'percentOff',
	'percentPayable',
	'percentOfHost',
	'answer',
] as const;

export type PriceMode = ( typeof PRICE_MODES )[ number ];

export const usesAmount = ( mode: string ) =>
	mode === 'fixed' || mode === 'amountOff';

export const usesPercent = ( mode: string ) => mode.startsWith( 'percent' );

/**
 * Whether the price starts from another one, which can be the current or the regular price.
 *
 * @param mode Of a price rule.
 */
export const usesBasis = ( mode: string ) =>
	mode === 'amountOff' || usesPercent( mode );

/**
 * Whether the result can be more than the current price of the product.
 *
 * @param mode Of a price rule.
 */
export const canExceedSale = ( mode: string ) =>
	usesAmount( mode ) || usesPercent( mode );

/**
 * The same price rule with another mode. An amount or percentage means something else then, so it is asked again.
 *
 * @param price       Of the document.
 * @param mode        New one.
 * @param isAccessory Whether shoppers can buy the product alone as well, so that a sale has to win.
 */
export function withPriceMode(
	price: JsonObject,
	mode: PriceMode,
	isAccessory = false
): JsonObject {
	const isNew = ! canExceedSale( textAt( price, 'mode' ) );
	const saleCap = isNew && isAccessory ? true : price.saleCap;

	return withMembers( price, {
		mode,
		amount: undefined,
		bps: undefined,
		basis: usesBasis( mode ) ? ( price.basis ?? 'active' ) : undefined,
		saleCap: canExceedSale( mode ) ? saleCap : undefined,
	} );
}

/** A product or variation that somebody picked. */
export interface ProductChoice {
	productId: number;
	variationId?: number;
	/** Of a variation: each value, or `{"ask": true}`. */
	attributes?: JsonObject;
	isVirtual: boolean;
}

export const productRef = ( choice: ProductChoice ): JsonObject => ( {
	productId: choice.productId,
	...( choice.variationId ? { variationId: choice.variationId } : {} ),
	...( choice.attributes ? { attributes: choice.attributes } : {} ),
} );

export const concreteId = ( ref: JsonObject ): number =>
	Number( ref.variationId ?? ref.productId ?? 0 );

export function newBinding( choice: ProductChoice, type: string ): JsonObject {
	const isAmount = type === 'amount';

	return {
		role: newId( 'b' ),
		...productRef( choice ),
		units: { per: 'host', count: 1 },
		price: { mode: isAmount ? 'answer' : 'catalog' },
		fulfillment: choice.isVirtual || isAmount ? 'virtual' : 'installed',
	};
}

/**
 * Nodes of which this screen changes nothing, or not everything.
 *
 * @param document Of the definition.
 */
export function fixedParts( document: JsonObject ): {
	nodes: JsonObject[];
	parents: JsonObject[];
} {
	const nodes = objectsAt( document, 'nodes' );

	return {
		nodes: nodes.filter( ( node ) => typeOf( node ) === null ),
		parents: nodes.filter(
			( node ) => listAt( node, 'children' ).length > 0
		),
	};
}

/**
 * The bindings of a node and of its options.
 *
 * @param node Of the document.
 */
export const bindingsOf = ( node: JsonObject ): JsonObject[] => [
	...objectsAt( node, 'bindings' ),
	...objectsAt( node, 'options' ).flatMap( ( option ) =>
		objectsAt( option, 'bindings' )
	),
];

export const productsOf = ( node: JsonObject ): JsonObject[] =>
	objectsAt( objectAt( node, 'source' ), 'products' );

/**
 * Every node with the ones inside it.
 *
 * @param nodes Of a document or a node.
 */
export function withChildren( nodes: JsonObject[] ): JsonObject[] {
	return nodes.flatMap( ( node ) => [
		node,
		...withChildren( objectsAt( node, 'children' ) ),
	] );
}

export const isHidden = ( part: JsonObject ) =>
	! flagAt( part, 'visible', true );
