import { isObject, type Json, type JsonObject } from './json';

export const COMPARISONS = [
	'eq',
	'ne',
	'in',
	'contains',
	'lt',
	'lte',
	'gt',
	'gte',
] as const;

export type Comparison = ( typeof COMPARISONS )[ number ];

const OPERATORS: readonly string[] = [
	'all',
	'any',
	'not',
	...COMPARISONS,
	'isSet',
	'isUnset',
	'between',
];

export type OperandSource =
	'field' | 'slot' | 'count' | 'attribute' | 'host' | 'customer';

const SOURCES: readonly string[] = [
	'field',
	'slot',
	'count',
	'attribute',
	'host',
	'customer',
];

export const isComparison = ( name: string ): name is Comparison =>
	( COMPARISONS as readonly string[] ).includes( name );

export interface Operand {
	source: OperandSource;
	name: string;
}

/**
 * What a condition reads, null when it is not written in a way that this screen knows.
 *
 * @param value Of the document.
 */
export function readOperand( value: Json | undefined ): Operand | null {
	const [ entry, ...others ] = isObject( value )
		? Object.entries( value )
		: [];

	return entry &&
		others.length === 0 &&
		SOURCES.includes( entry[ 0 ] ) &&
		typeof entry[ 1 ] === 'string'
		? { source: entry[ 0 ] as OperandSource, name: entry[ 1 ] }
		: null;
}

export const printOperand = ( { source, name }: Operand ): JsonObject => ( {
	[ source ]: name,
} );

/**
 * Whether the operand reads a node of the document.
 * @param operand
 * @param operand.source
 */
export const readsNode = ( { source }: Operand ) =>
	source === 'field' || source === 'slot' || source === 'count';

/** One condition with one operator. */
export type Condition =
	| { operator: 'all' | 'any'; parts: JsonObject[] }
	| { operator: 'not'; part: JsonObject }
	| { operator: Comparison; operand: Operand; literal: Json }
	| { operator: 'isSet' | 'isUnset'; operand: Operand }
	| { operator: 'between'; from: string; to: string };

/**
 * A condition as the editor shows it. Null when this screen cannot edit it: several operators in one object, or
 * something that it does not know.
 *
 * @param value Of the document.
 */
export function readCondition( value: JsonObject ): Condition | null {
	const [ entry, ...others ] = Object.entries( value );

	if ( ! entry || others.length > 0 ) {
		return null;
	}

	const [ operator, content ] = entry;

	if ( operator === 'all' || operator === 'any' ) {
		return Array.isArray( content ) && content.every( isObject )
			? { operator, parts: content }
			: null;
	}

	if ( operator === 'not' ) {
		return isObject( content ) ? { operator, part: content } : null;
	}

	if ( operator === 'between' ) {
		return isObject( content ) &&
			typeof content.from === 'string' &&
			typeof content.to === 'string' &&
			Object.keys( content ).length === 2
			? { operator, from: content.from, to: content.to }
			: null;
	}

	if ( isComparison( operator ) ) {
		const [ first, literal, ...more ] = Array.isArray( content )
			? content
			: [];
		const operand = readOperand( first );
		return operand && literal !== undefined && more.length === 0
			? { operator, operand, literal }
			: null;
	}

	const operand = readOperand( content );

	return operand && ( operator === 'isSet' || operator === 'isUnset' )
		? { operator, operand }
		: null;
}

export function printCondition( condition: Condition ): JsonObject {
	switch ( condition.operator ) {
		case 'all':
		case 'any':
			return { [ condition.operator ]: condition.parts };
		case 'not':
			return { not: condition.part };
		case 'between':
			return { between: { from: condition.from, to: condition.to } };
		case 'isSet':
		case 'isUnset':
			return {
				[ condition.operator ]: printOperand( condition.operand ),
			};
		default:
			return {
				[ condition.operator ]: [
					printOperand( condition.operand ),
					condition.literal,
				],
			};
	}
}

/**
 * Several operators in one object mean that all of them hold. The same as a group, which can be edited.
 *
 * @param value Of the document.
 */
export const canSplit = ( value: JsonObject ) =>
	Object.keys( value ).length > 1 &&
	Object.keys( value ).every( ( key ) => OPERATORS.includes( key ) );

export const splitCondition = ( value: JsonObject ): JsonObject => ( {
	all: Object.entries( value ).map( ( [ key, content ] ) => ( {
		[ key ]: content,
	} ) ),
} );

/** A condition that reads something: a comparison or a test. */
export type Leaf = Extract< Condition, { operand: Operand } >;

/** A condition, or what it always is. */
export type Truth = JsonObject | boolean;

/**
 * What becomes of a leaf.
 *
 * `isPositive` is false below an odd number of `not`. A leaf that can never be said is false in the one case and true
 * in the other, because then the rule does not hold either way.
 */
export type LeafRewrite = ( leaf: Leaf, isPositive: boolean ) => Truth;

/**
 * A condition with other leaves. Parts that are settled then are taken out, without a change in when the whole holds.
 *
 * @param condition  Of the document. What this screen does not know in it stays as it is.
 * @param rewrite    For each leaf.
 * @param isPositive See LeafRewrite.
 */
export function rewriteCondition(
	condition: JsonObject,
	rewrite: LeafRewrite,
	isPositive = true
): Truth {
	const results = Object.entries( condition ).map( ( [ name, content ] ) =>
		rewriteMember( { [ name ]: content }, rewrite, isPositive )
	);

	if ( results.includes( false ) ) {
		return false;
	}

	const kept = results.filter( ( result ) => typeof result !== 'boolean' );

	if ( results.length > 0 && kept.length === 0 ) {
		return true;
	}

	const merged: JsonObject = Object.assign( {}, ...kept );

	// Two of them can have become the same operator.
	return Object.keys( merged ).length === kept.length
		? merged
		: { all: kept };
}

function rewriteMember(
	member: JsonObject,
	rewrite: LeafRewrite,
	isPositive: boolean
): Truth {
	const condition = readCondition( member );

	if ( condition === null || condition.operator === 'between' ) {
		return member;
	}

	if ( condition.operator === 'not' ) {
		const part = rewriteCondition( condition.part, rewrite, ! isPositive );
		return typeof part === 'boolean' ? ! part : { not: part };
	}

	if ( 'operand' in condition ) {
		return rewrite( condition, isPositive );
	}

	const isAny = condition.operator === 'any';
	const parts = condition.parts.map( ( part ) =>
		rewriteCondition( part, rewrite, isPositive )
	);

	if ( parts.includes( isAny ) ) {
		return isAny;
	}

	const left = parts.filter( ( part ) => typeof part !== 'boolean' );

	return parts.length > 0 && left.length === 0
		? ! isAny
		: { [ condition.operator ]: left };
}
