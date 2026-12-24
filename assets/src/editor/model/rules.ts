import {
	type LeafRewrite,
	type Leaf,
	printCondition,
	readsNode,
	rewriteCondition,
	type Truth,
} from './conditions';
import {
	isObject,
	type Json,
	type JsonObject,
	listAt,
	textAt,
	withMembers,
} from './json';

export const EFFECTS = [
	'hide',
	'disable',
	'require',
	'allowOnly',
	'exclude',
	'units',
] as const;

export type EffectName = ( typeof EFFECTS )[ number ];

/** Always true: nobody buys less than one. */
const ALWAYS: JsonObject = { gte: [ { host: 'quantity' }, 1 ] };

/** What is gone from the document. */
export interface Removed {
	node: string;
	/** Only this option of the node. */
	option?: string;
	/** Only this product of the node. */
	product?: number;
}

/**
 * A rule after something that it may name is gone, null when it has nothing to say any more. Its other parts apply
 * exactly when they did. A rule that does not name it comes back as the same object.
 *
 * @param rule    Of the document.
 * @param removed What went.
 */
export function withoutReferences(
	rule: JsonObject,
	removed: Removed
): JsonObject | null {
	const effects = listAt( rule, 'then' );
	const then = effects.flatMap( ( effect ) => {
		const next = isObject( effect )
			? cleanEffect( effect, removed )
			: effect;
		return next === null ? [] : [ next ];
	} );
	const when = isObject( rule.when )
		? rewriteCondition( rule.when, forget( removed ) )
		: rule.when;

	if ( when === false || ( then.length === 0 && effects.length > 0 ) ) {
		return null;
	}

	const next = withMembers( rule, {
		when: when === true ? ALWAYS : when,
		...( effects.length > 0 ? { then } : {} ),
	} );

	return JSON.stringify( next ) === JSON.stringify( rule ) ? rule : next;
}

function forget( removed: Removed ): LeafRewrite {
	const gone = removed.option ?? removed.product;

	return ( leaf, isPositive ) => {
		const { operator, operand } = leaf;

		if ( ! readsNode( operand ) || operand.name !== removed.node ) {
			return printCondition( leaf );
		}

		if ( gone !== undefined ) {
			return operand.source === 'count' || ! ( 'literal' in leaf )
				? printCondition( leaf )
				: withoutValue( leaf, gone, isPositive );
		}

		if ( operand.source === 'count' ) {
			return isZero( leaf );
		}

		// Nothing is ever chosen there. A comparison without a value cannot be said, and neither can its opposite.
		return operator === 'isUnset'
			? true
			: operator !== 'isSet' && ! isPositive;
	};
}

/**
 * A comparison with a value that no answer has any more.
 *
 * @param leaf       Of the condition.
 * @param gone       The value.
 * @param isPositive See LeafRewrite.
 */
function withoutValue(
	leaf: Extract< Leaf, { literal: Json } >,
	gone: string | number,
	isPositive: boolean
): Truth {
	const { operator, operand, literal } = leaf;

	if ( operator === 'in' && Array.isArray( literal ) ) {
		const left = literal.filter( ( value ) => value !== gone );

		if ( left.length > 0 ) {
			return printCondition( { ...leaf, literal: left } );
		}
	} else if ( literal !== gone ) {
		return printCondition( leaf );
	}

	// Every answer that there is differs from it.
	if ( operator === 'ne' ) {
		return isPositive
			? printCondition( { operator: 'isSet', operand } )
			: true;
	}

	return isPositive
		? false
		: printCondition( { operator: 'isUnset', operand } );
}

/**
 * Whether the leaf holds when nothing is counted.
 *
 * @param leaf Of the condition.
 */
function isZero( leaf: Leaf ): boolean {
	const literal = 'literal' in leaf ? leaf.literal : null;
	const number = typeof literal === 'number' ? literal : NaN;

	switch ( leaf.operator ) {
		case 'eq':
			return number === 0;
		case 'ne':
			return number !== 0;
		case 'in':
			return Array.isArray( literal ) && literal.includes( 0 );
		case 'lt':
			return number > 0;
		case 'lte':
			return number >= 0;
		case 'gt':
			return number < 0;
		case 'gte':
			return number <= 0;
		default:
			return leaf.operator === 'isSet';
	}
}

function cleanEffect(
	effect: JsonObject,
	removed: Removed
): JsonObject | null {
	const next = { ...effect };

	for ( const name of EFFECTS ) {
		const target = effect[ name ];

		if (
			! isObject( target ) ||
			( target.field !== removed.node && target.slot !== removed.node )
		) {
			continue;
		}

		const products = listAt( target, 'products' );
		const left = products.filter( ( id ) => id !== removed.product );
		const isMeant =
			removed.product === undefined
				? removed.option === undefined ||
					target.option === removed.option
				: name === 'exclude' &&
					products.length > 0 &&
					left.length === 0;

		if ( isMeant ) {
			delete next[ name ];
		} else if ( left.length < products.length ) {
			next[ name ] = { ...target, products: left };
		}
	}

	return Object.keys( next ).length === 0 ? null : next;
}

/** New IDs by old ones. */
export interface Renamed {
	nodes: Map< string, string >;
	/** Of the options, by the old ID of their node. */
	options: Map< string, Map< string, string > >;
}

/**
 * A rule that names nodes and options by their new IDs.
 *
 * @param rule    Of the document.
 * @param renamed By old ID.
 */
export function withNewNames( rule: JsonObject, renamed: Renamed ): JsonObject {
	const nodeName = ( id: string ) => renamed.nodes.get( id ) ?? id;
	const optionName = ( node: string, value: Json ): Json =>
		( typeof value === 'string'
			? renamed.options.get( node )?.get( value )
			: undefined ) ?? value;

	const rename: LeafRewrite = ( leaf ) => {
		const { operand } = leaf;

		if ( ! readsNode( operand ) ) {
			return printCondition( leaf );
		}

		const next = { ...operand, name: nodeName( operand.name ) };

		if ( ! ( 'literal' in leaf ) ) {
			return printCondition( { ...leaf, operand: next } );
		}

		return printCondition( {
			...leaf,
			operand: next,
			literal: Array.isArray( leaf.literal )
				? leaf.literal.map( ( value ) =>
						optionName( operand.name, value )
					)
				: optionName( operand.name, leaf.literal ),
		} );
	};

	const when = isObject( rule.when )
		? rewriteCondition( rule.when, rename )
		: undefined;

	return {
		...rule,
		...( isObject( when ) ? { when } : {} ),
		...( Array.isArray( rule.then )
			? {
					then: rule.then.map( ( effect ) =>
						isObject( effect )
							? renameEffect( effect, nodeName, optionName )
							: effect
					),
				}
			: {} ),
	};
}

function renameEffect(
	effect: JsonObject,
	nodeName: ( id: string ) => string,
	optionName: ( node: string, option: Json ) => Json
): JsonObject {
	return Object.fromEntries(
		Object.entries( effect ).map( ( [ name, target ] ) => {
			const aim = isObject( target ) ? targetOf( target ) : null;

			return [
				name,
				isObject( target ) && aim
					? {
							...target,
							[ aim.word ]: nodeName( aim.node ),
							...( target.option === undefined
								? {}
								: {
										option: optionName(
											aim.node,
											target.option
										),
									} ),
						}
					: target,
			];
		} )
	);
}

/**
 * Comparisons that fit after a choice takes one answer or several.
 *
 * @param rule     Of the document.
 * @param node     The choice or slot.
 * @param multiple Whether it takes several now.
 */
export function withAnswerCount(
	rule: JsonObject,
	node: string,
	multiple: boolean
): JsonObject {
	const adapt: LeafRewrite = ( leaf ) => {
		const { operator, operand } = leaf;

		if (
			operand.name !== node ||
			operand.source === 'count' ||
			! readsNode( operand ) ||
			! ( 'literal' in leaf )
		) {
			return printCondition( leaf );
		}

		if ( multiple && operator === 'in' && Array.isArray( leaf.literal ) ) {
			return {
				any: leaf.literal.map( ( literal ) =>
					printCondition( { operator: 'contains', operand, literal } )
				),
			};
		}

		const from = multiple ? 'eq' : 'contains';
		const to = multiple ? 'contains' : 'eq';

		return printCondition(
			operator === from ? { ...leaf, operator: to } : leaf
		);
	};

	const when = isObject( rule.when )
		? rewriteCondition( rule.when, adapt )
		: undefined;

	return isObject( when ) ? { ...rule, when } : rule;
}

export interface EffectTarget {
	word: 'field' | 'slot';
	node: string;
	option?: string;
}

/**
 * The node or option that an effect is about, null when it names none or two.
 *
 * @param target Of an effect.
 */
export function targetOf( target: JsonObject ): EffectTarget | null {
	const field = textAt( target, 'field' );
	const slot = textAt( target, 'slot' );

	if ( ( field === '' ) === ( slot === '' ) ) {
		return null;
	}

	const option = textAt( target, 'option' );

	return {
		word: field ? 'field' : 'slot',
		node: field || slot,
		...( option ? { option } : {} ),
	};
}
