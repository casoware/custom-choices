import { __, _x, sprintf } from '@wordpress/i18n';
import {
	effectLabels,
	hostLabels,
	operatorLabels,
	typeLabels,
	unnamed,
} from '../labels';
import { type Condition, type Operand, readCondition } from './conditions';
import {
	isObject,
	type Json,
	type JsonObject,
	listAt,
	objectsAt,
	textAt,
} from './json';
import { typeOf, withChildren } from './nodes';
import { EFFECTS, targetOf } from './rules';

/** Names of products by ID. */
export type ProductNames = ( id: number ) => string;

export function nodeLabel( node: JsonObject ): string {
	const type = typeOf( node );
	return (
		textAt( node, 'label' ) ||
		( type === 'separator'
			? typeLabels().separator
			: textAt( node, 'content' )
					.replace( /<[^>]*>/g, ' ' )
					.trim()
					.slice( 0, 60 ) ) ||
		unnamed()
	);
}

export const optionLabel = ( option: JsonObject ) =>
	textAt( option, 'label' ) || unnamed();

/** Finds the words for what rules name by ID. */
export class Glossary {
	private readonly nodes: Map< string, JsonObject >;

	constructor(
		document: JsonObject,
		readonly product: ProductNames
	) {
		this.nodes = new Map(
			withChildren( objectsAt( document, 'nodes' ) ).map( ( node ) => [
				textAt( node, 'id' ),
				node,
			] )
		);
	}

	find( id: string ): JsonObject | undefined {
		return this.nodes.get( id );
	}

	node( id: string ): string {
		const node = this.nodes.get( id );
		return node
			? nodeLabel( node )
			: /* translators: %s: ID of a choice. */
				sprintf( __( 'missing: %s', 'casoware-custom-choices' ), id );
	}

	option( node: string, id: string ): string {
		if ( id === '' ) {
			return '…';
		}

		const option = objectsAt( this.nodes.get( node ), 'options' ).find(
			( one ) => one.id === id
		);
		return option
			? optionLabel( option )
			: /* translators: %s: ID of an option. */
				sprintf( __( 'missing: %s', 'casoware-custom-choices' ), id );
	}

	operand( { source, name }: Operand ): string {
		switch ( source ) {
			case 'field':
			case 'slot':
				return this.node( name );
			case 'count':
				return sprintf(
					/* translators: %s: label of a choice. */
					__( 'Number of products in %s', 'casoware-custom-choices' ),
					this.node( name )
				);
			case 'attribute':
				return sprintf(
					/* translators: %s: name of a product attribute. */
					__( 'Attribute %s', 'casoware-custom-choices' ),
					name.replace( /^pa_/, '' )
				);
			case 'customer':
				return __( 'Customer role', 'casoware-custom-choices' );
			default:
				return hostLabels()[ name ] ?? name;
		}
	}

	value( operand: Operand, literal: Json ): string {
		if ( Array.isArray( literal ) ) {
			return literal
				.map( ( one ) => this.value( operand, one ) )
				.join( ', ' );
		}

		if ( typeof literal === 'boolean' ) {
			return literal
				? __( 'yes', 'casoware-custom-choices' )
				: __( 'no', 'casoware-custom-choices' );
		}

		if ( operand.source === 'field' && typeof literal === 'string' ) {
			return listAt( this.nodes.get( operand.name ), 'options' ).length >
				0
				? this.option( operand.name, literal )
				: literal;
		}

		const isProduct =
			operand.source === 'slot' ||
			( operand.source === 'host' && operand.name !== 'quantity' );

		if ( isProduct && literal === 0 ) {
			return '…';
		}

		return isProduct && typeof literal === 'number'
			? this.product( literal )
			: String(
					isObject( literal ) ? JSON.stringify( literal ) : literal
				);
	}

	condition( value: JsonObject ): string {
		const condition = readCondition( value );
		return condition
			? this.known( condition )
			: __( 'a condition of its own kind', 'casoware-custom-choices' );
	}

	effect( effect: JsonObject ): string {
		return EFFECTS.flatMap( ( name ) => {
			const target = effect[ name ];
			const aim = isObject( target ) ? targetOf( target ) : null;

			if ( ! aim || ! isObject( target ) ) {
				return [];
			}

			const products = listAt( target, 'products' )
				.map( ( id ) => this.product( Number( id ) ) )
				.join( ', ' );
			const where = aim.option
				? `${ this.node( aim.node ) } › ${ this.option(
						aim.node,
						aim.option
					) }`
				: this.node( aim.node );
			const limits = [
				[ '≥', target.min ],
				[ '≤', target.max ],
			]
				.filter( ( [ , limit ] ) => limit !== undefined )
				.map( ( [ sign, limit ] ) => `${ sign } ${ limit }` )
				.join( ', ' );

			return [
				`${ effectLabels()[ name ] }: ${ where }${
					products || limits ? ` (${ products || limits })` : ''
				}`,
			];
		} ).join( '; ' );
	}

	/**
	 * A rule in one line.
	 *
	 * @param rule Of the document.
	 */
	rule( rule: JsonObject ): string {
		const when = isObject( rule.when ) ? this.condition( rule.when ) : '…';
		const then = objectsAt( rule, 'then' )
			.map( ( effect ) => this.effect( effect ) )
			.filter( Boolean )
			.join( '; ' );
		return sprintf(
			/* translators: 1: condition, 2: what happens then. */
			__( 'If %1$s → %2$s', 'casoware-custom-choices' ),
			when,
			then || '…'
		);
	}

	private known( condition: Condition ): string {
		switch ( condition.operator ) {
			case 'all':
			case 'any': {
				const word =
					condition.operator === 'all'
						? __( 'and', 'casoware-custom-choices' )
						: __( 'or', 'casoware-custom-choices' );
				const parts = condition.parts.map( ( part ) =>
					this.condition( part )
				);
				return parts.length > 1
					? `(${ parts.join( ` ${ word } ` ) })`
					: ( parts[ 0 ] ?? '…' );
			}
			case 'not':
				return sprintf(
					/* translators: %s: condition. */
					__( 'not %s', 'casoware-custom-choices' ),
					this.condition( condition.part )
				);
			case 'between':
				return sprintf(
					/* translators: 1 and 2: dates. */
					__(
						'today is from %1$s to %2$s',
						'casoware-custom-choices'
					),
					condition.from,
					condition.to
				);
			case 'isSet':
			case 'isUnset':
				return sprintf(
					/* translators: 1: a choice or a property of the purchase, 2: "is answered" or "is not answered". */
					_x( '%1$s %2$s', 'condition', 'casoware-custom-choices' ),
					this.operand( condition.operand ),
					operatorLabels()[ condition.operator ] ?? ''
				);
			default:
				return sprintf(
					/* translators: 1: a choice or a property of the purchase, 2: a comparison, such as "is at least", 3: what it is compared with. */
					__( '%1$s %2$s “%3$s”', 'casoware-custom-choices' ),
					this.operand( condition.operand ),
					operatorLabels()[ condition.operator ] ?? '',
					this.value( condition.operand, condition.literal )
				);
		}
	}
}
