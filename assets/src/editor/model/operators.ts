import type { Operand } from './conditions';
import { type Json, type JsonObject, objectsAt, textAt } from './json';
import {
	concreteId,
	familyOf,
	isMultiple,
	offersProducts,
	productsOf,
	takesInput,
	typeOf,
	withChildren,
} from './nodes';
import type { EffectName } from './rules';

/** What an operand is compared with. */
export type LiteralKind =
	'option' | 'product' | 'number' | 'integer' | 'boolean' | 'role' | 'text';

const EQUALITY = [ 'eq', 'ne', 'in' ];
const ORDER = [ 'lt', 'lte', 'gt', 'gte' ];
const SET = [ 'isSet', 'isUnset' ];

/**
 * How a value can be read by a rule, which are the rules of the engine.
 *
 * @param operand
 * @param operand.source
 * @param operand.name
 * @param node           That it names, if any.
 */
export function comparisonOf(
	{ source, name }: Operand,
	node: JsonObject | undefined
): { kind: LiteralKind; operators: string[] } {
	const type = node ? typeOf( node ) : null;

	switch ( source ) {
		case 'slot':
			return {
				kind: 'product',
				operators: isMany( node )
					? [ 'contains', ...SET ]
					: [ ...EQUALITY, ...SET ],
			};
		case 'count':
			return {
				kind: 'integer',
				operators: [ ...EQUALITY.slice( 0, 2 ), ...ORDER ],
			};
		case 'host':
			return name === 'quantity'
				? { kind: 'integer', operators: [ ...EQUALITY, ...ORDER ] }
				: { kind: 'product', operators: EQUALITY };
		case 'customer':
			return { kind: 'role', operators: [ 'contains', ...EQUALITY ] };
		case 'attribute':
			return { kind: 'text', operators: [ ...EQUALITY, ...SET ] };
	}

	switch ( familyOf( type ) ) {
		case 'choice':
			return {
				kind: 'option',
				operators: isMultiple( type ?? '' )
					? [ 'contains', ...SET ]
					: [ ...EQUALITY, ...SET ],
			};
		case 'number':
			return {
				kind: 'number',
				operators: [ ...EQUALITY, ...ORDER, ...SET ],
			};
		case 'toggle':
			return {
				kind: 'boolean',
				operators: [ ...EQUALITY.slice( 0, 2 ), ...SET ],
			};
		default:
			return { kind: 'text', operators: [ ...EQUALITY, ...SET ] };
	}
}

const isMany = ( node: JsonObject | undefined ) => {
	const select = node?.select;

	if ( node?.kind === 'box' ) {
		return true;
	}

	return (
		typeof select === 'object' &&
		select !== null &&
		! Array.isArray( select ) &&
		Number( select.max ?? 1 ) > 1
	);
};

/**
 * What a new comparison starts with.
 * @param kind
 */
export function firstLiteral( kind: LiteralKind ): Json {
	switch ( kind ) {
		case 'boolean':
			return true;
		case 'number':
		case 'integer':
			return 1;
		case 'product':
			return 0;
		default:
			return '';
	}
}

/**
 * Whether an effect can have this target.
 *
 * @param effect
 * @param node   Of the document.
 * @param option Whether one of its options is meant.
 */
export function canAim(
	effect: EffectName,
	node: JsonObject,
	option = false
): boolean {
	const type = typeOf( node );

	if ( effect === 'hide' || effect === 'disable' ) {
		return option || effect === 'hide' || takesInput( type );
	}

	return (
		! option &&
		( effect === 'require' ? takesInput( type ) : offersProducts( type ) )
	);
}

/**
 * The nodes that rules can name.
 *
 * @param document
 */
export const nodesForRules = ( document: JsonObject ) =>
	withChildren( objectsAt( document, 'nodes' ) ).filter(
		( node ) => typeOf( node ) !== null && textAt( node, 'id' ) !== ''
	);

export const productIds = ( node: JsonObject | undefined ) =>
	node ? productsOf( node ).map( concreteId ) : [];
