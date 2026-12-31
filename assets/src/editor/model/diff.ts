import { __, sprintf } from '@wordpress/i18n';
import { typeLabels } from '../labels';
import type { MoneyFormat } from './amounts';
import {
	Glossary,
	nodeLabel,
	optionLabel,
	type ProductNames,
} from './describe';
import {
	isObject,
	type Json,
	type JsonObject,
	objectAt,
	objectsAt,
	printJson,
	textAt,
	withMembers,
} from './json';
import { concreteId, productsOf, typeOf } from './nodes';
import {
	propertyLabels,
	type TargetNames,
	targetText,
	valueText,
} from './values';

export interface Difference {
	kind: 'added' | 'removed' | 'changed' | 'moved';
	/** Such as "Length › Long". */
	where: string;
	what: string;
	before: string;
	after: string;
}

export interface Words {
	format: MoneyFormat;
	product: ProductNames;
	target: TargetNames;
	shippingClass: ( id: number ) => string;
}

const same = ( a: Json | undefined, b: Json | undefined ) =>
	a === b || sorted( a ) === sorted( b );

/**
 * JSON that does not depend on the order of the members.
 *
 * @param value Of a document.
 */
function sorted( value: Json | undefined ): string {
	return value === undefined
		? ''
		: JSON.stringify( value, ( _, part: Json ) =>
				isObject( part )
					? Object.fromEntries(
							Object.entries( part ).sort( ( [ a ], [ b ] ) =>
								a < b ? -1 : 1
							)
						)
					: part
			);
}

const keysOf = ( ...parts: JsonObject[] ) => [
	...new Set( parts.flatMap( ( part ) => Object.keys( part ) ) ),
];

/** Compares two documents of one definition, for reading. */
class Comparison {
	readonly found: Difference[] = [];
	private readonly labels = propertyLabels();
	private readonly old: Glossary;
	private readonly young: Glossary;

	constructor(
		private readonly before: JsonObject,
		private readonly after: JsonObject,
		private readonly words: Words
	) {
		this.old = new Glossary( before, words.product );
		this.young = new Glossary( after, words.product );
	}

	run(): Difference[] {
		this.settings();
		this.targets();
		this.nodes();
		this.rules();
		this.translations();
		return this.found;
	}

	private settings(): void {
		const where = __( 'Settings', 'casoware-custom-choices' );
		const own = ( document: JsonObject ) => {
			const {
				schemaVersion,
				id,
				revision,
				targets,
				nodes,
				rules,
				translations,
				...rest
			} = document;
			return rest;
		};
		const [ before, after ] = [ own( this.before ), own( this.after ) ];

		this.properties(
			where,
			{ ...before, package: null },
			{ ...after, package: null }
		);
		this.properties(
			where,
			objectAt( before, 'package' ),
			objectAt( after, 'package' )
		);
	}

	private targets(): void {
		for ( const [ side, where ] of [
			[ 'include', __( 'Where it applies', 'casoware-custom-choices' ) ],
			[ 'exclude', __( 'Exclusions', 'casoware-custom-choices' ) ],
		] as const ) {
			this.list(
				where,
				objectsAt( objectAt( this.before, 'targets' ), side ),
				objectsAt( objectAt( this.after, 'targets' ), side ),
				( target ) => sorted( target ),
				( target ) => targetText( target, this.words.target )
			);
		}
	}

	private nodes(): void {
		this.list(
			__( 'Choices', 'casoware-custom-choices' ),
			objectsAt( this.before, 'nodes' ),
			objectsAt( this.after, 'nodes' ),
			( node ) => textAt( node, 'id' ),
			( node ) => {
				const type = typeOf( node );
				return `${ nodeLabel( node ) } (${
					type ? typeLabels()[ type ] : textAt( node, 'kind' )
				})`;
			},
			( before, after ) => this.node( before, after )
		);
	}

	private node( before: JsonObject, after: JsonObject ): void {
		const where = nodeLabel( after );
		const own = ( node: JsonObject ) => {
			const { options, bindings, source, constraints, ...rest } = node;
			return rest;
		};

		this.properties( where, own( before ), own( after ) );
		this.properties(
			where,
			objectAt( before, 'constraints' ),
			objectAt( after, 'constraints' )
		);
		this.bindings( where, before, after );
		this.list(
			where,
			productsOf( before ),
			productsOf( after ),
			( product ) => sorted( product ),
			( product ) => this.words.product( concreteId( product ) )
		);
		this.list(
			where,
			objectsAt( before, 'options' ),
			objectsAt( after, 'options' ),
			( option ) => textAt( option, 'id' ),
			optionLabel,
			( old, young ) => {
				const inside = `${ where } › ${ optionLabel( young ) }`;
				this.properties(
					inside,
					withMembers( old, { bindings: undefined } ),
					withMembers( young, { bindings: undefined } )
				);
				this.bindings( inside, old, young );
			}
		);
	}

	private bindings(
		where: string,
		before: JsonObject,
		after: JsonObject
	): void {
		const name = ( binding: JsonObject ) =>
			this.words.product( concreteId( binding ) );

		this.list(
			where,
			objectsAt( before, 'bindings' ),
			objectsAt( after, 'bindings' ),
			( binding ) => textAt( binding, 'role' ),
			name,
			( old, young ) =>
				this.properties( `${ where } › ${ name( young ) }`, old, young )
		);
	}

	private rules(): void {
		const where = __( 'Rules', 'casoware-custom-choices' );
		const id = ( rule: JsonObject ) => textAt( rule, 'id' );
		const before = objectsAt( this.before, 'rules' );
		const after = objectsAt( this.after, 'rules' );

		this.list(
			where,
			before,
			after,
			id,
			( rule ) =>
				( after.includes( rule ) ? this.young : this.old ).rule( rule ),
			( old, young ) => {
				const { reason: first, ...oldRule } = old;
				const { reason: second, ...youngRule } = young;

				if ( ! same( oldRule, youngRule ) ) {
					this.add(
						'changed',
						where,
						__( 'Rule', 'casoware-custom-choices' ),
						this.old.rule( old ),
						this.young.rule( young )
					);
				}

				this.properties(
					`${ where } › ${ this.young.rule( young ) }`,
					first === undefined ? {} : { reason: first },
					second === undefined ? {} : { reason: second }
				);
			}
		);
	}

	private translations(): void {
		const before = objectAt( this.before, 'translations' );
		const after = objectAt( this.after, 'translations' );

		for ( const locale of keysOf( before, after ) ) {
			const [ old, young ] = [
				objectAt( before, locale ),
				objectAt( after, locale ),
			];

			for ( const key of keysOf( old, young ) ) {
				if ( ! same( old[ key ], young[ key ] ) ) {
					this.add(
						'changed',
						sprintf(
							/* translators: %s: code of a language. */
							__( 'Translation %s', 'casoware-custom-choices' ),
							locale
						),
						key,
						textAt( old, key ),
						textAt( young, key )
					);
				}
			}
		}
	}

	/**
	 * What came, went, changed and moved in a list.
	 *
	 * @param where   Whose list.
	 * @param before  Items.
	 * @param after   Items.
	 * @param id      Tells which items are the same one.
	 * @param name    For reading.
	 * @param compare For an item that is in both.
	 */
	private list(
		where: string,
		before: JsonObject[],
		after: JsonObject[],
		id: ( item: JsonObject ) => string,
		name: ( item: JsonObject ) => string,
		compare?: ( before: JsonObject, after: JsonObject ) => void
	): void {
		const old = new Map( before.map( ( item ) => [ id( item ), item ] ) );
		const young = new Map( after.map( ( item ) => [ id( item ), item ] ) );

		for ( const [ key, item ] of old ) {
			if ( ! young.has( key ) ) {
				this.add( 'removed', where, '', name( item ), '' );
			}
		}

		for ( const [ key, item ] of young ) {
			const partner = old.get( key );

			if ( ! partner ) {
				this.add( 'added', where, '', '', name( item ) );
			} else if ( compare && ! same( partner, item ) ) {
				compare( partner, item );
			}
		}

		const order = ( map: typeof old, other: typeof old ) =>
			[ ...map ].filter( ( [ key ] ) => other.has( key ) );
		const [ first, second ] = [ order( old, young ), order( young, old ) ];

		if ( first.some( ( [ key ], at ) => second[ at ]?.[ 0 ] !== key ) ) {
			const names = ( list: typeof first ) =>
				list.map( ( [ , item ] ) => name( item ) ).join( ', ' );
			this.add(
				'moved',
				where,
				__( 'Order', 'casoware-custom-choices' ),
				names( first ),
				names( second )
			);
		}
	}

	private properties(
		where: string,
		before: JsonObject,
		after: JsonObject
	): void {
		for ( const key of keysOf( before, after ) ) {
			if ( ! same( before[ key ], after[ key ] ) ) {
				this.add(
					'changed',
					where,
					this.labels[ key ] ?? key,
					this.value( this.old, before, key ),
					this.value( this.young, after, key )
				);
			}
		}
	}

	private value( words: Glossary, part: JsonObject, key: string ): string {
		const value = part[ key ];
		const id = textAt( part, 'id' );

		if (
			( key === 'default' || key === 'relativeTo' ) &&
			value !== undefined
		) {
			return words.value( { source: 'field', name: id }, value );
		}

		if (
			( key === 'productId' || key === 'variationId' ) &&
			typeof value === 'number'
		) {
			return this.words.product( value );
		}

		if ( key === 'shippingClass' && typeof value === 'number' ) {
			return this.words.shippingClass( value );
		}

		return key === 'children' && value !== undefined
			? printJson( value )
			: valueText( key, value, this.words.format );
	}

	private add(
		kind: Difference[ 'kind' ],
		where: string,
		what: string,
		before: string,
		after: string
	): void {
		this.found.push( { kind, where, what, before, after } );
	}
}

/**
 * What is different in the second document. The number of the revision and the ID do not count.
 *
 * @param before The older document.
 * @param after  The younger one.
 * @param words  Names of products, terms and shipping classes.
 */
export const compareDocuments = (
	before: JsonObject,
	after: JsonObject,
	words: Words
): Difference[] => new Comparison( before, after, words ).run();
