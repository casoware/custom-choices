import { newId } from './ids';
import {
	insertItem,
	isObject,
	type Json,
	type JsonObject,
	listAt,
	objectAt,
	objectsAt,
	parseJson,
	printJson,
	textAt,
	withItem,
	withMembers,
} from './json';
import {
	bindingsOf,
	concreteId,
	isMultiple,
	type NodeType,
	productsOf,
	typeOf,
	withChildren,
	withType,
} from './nodes';
import {
	type Removed,
	type Renamed,
	withAnswerCount,
	withNewNames,
	withoutReferences,
} from './rules';

const NODE_TEXTS = [ 'label', 'help', 'placeholder' ];
const OPTION_TEXTS = [ 'label', 'help' ];

/**
 * The names of the translations of one node, by the name that they have in a copy.
 *
 * @param node Of the document.
 * @param id   Of the copy.
 * @param copy New IDs of the options.
 */
function translationKeys(
	node: JsonObject,
	id = textAt( node, 'id' ),
	copy?: Map< string, string >
): Map< string, string > {
	const own = textAt( node, 'id' );
	const options = objectsAt( node, 'options' ).map( ( option ) =>
		textAt( option, 'id' )
	);

	return new Map( [
		...NODE_TEXTS.map(
			( text ) => [ `${ own }.${ text }`, `${ id }.${ text }` ] as const
		),
		...options.flatMap( ( option ) =>
			OPTION_TEXTS.map(
				( text ) =>
					[
						`${ own }.${ option }.${ text }`,
						`${ id }.${ copy?.get( option ) ?? option }.${ text }`,
					] as const
			)
		),
	] );
}

/**
 * The translations with other texts in each language. Languages without texts go.
 *
 * @param document Of the definition.
 * @param change   Gets the texts of one language.
 */
function withTranslations(
	document: JsonObject,
	change: ( texts: JsonObject, locale: string ) => JsonObject
): JsonObject {
	if ( ! isObject( document.translations ) ) {
		return document;
	}

	const translations = Object.fromEntries(
		Object.entries( document.translations ).flatMap(
			( [ locale, texts ] ) => {
				const next = isObject( texts )
					? change( texts, locale )
					: texts;
				return isObject( next ) && Object.keys( next ).length === 0
					? []
					: [ [ locale, next ] ];
			}
		)
	);

	return withMembers( document, {
		translations:
			Object.keys( translations ).length > 0 ? translations : undefined,
	} );
}

const withoutKeys = ( texts: JsonObject, keys: ReadonlySet< string > ) =>
	Object.fromEntries(
		Object.entries( texts ).filter( ( [ key ] ) => ! keys.has( key ) )
	);

function withoutRuleReferences(
	document: JsonObject,
	removed: Removed
): JsonObject {
	const gone = new Set< string >();
	const rules = listAt( document, 'rules' ).flatMap( ( rule ) => {
		const next = isObject( rule )
			? withoutReferences( rule, removed )
			: rule;

		if ( next === null && isObject( rule ) ) {
			gone.add( `rules.${ textAt( rule, 'id' ) }.reason` );
		}

		return next === null ? [] : [ next ];
	} );

	return withTranslations(
		'rules' in document ? { ...document, rules } : document,
		( texts ) => withoutKeys( texts, gone )
	);
}

/**
 * The rules that go or change with something.
 *
 * @param document Of the definition.
 * @param removed  What would go.
 */
export function affectedRules(
	document: JsonObject,
	removed: Removed
): { deleted: JsonObject[]; changed: JsonObject[] } {
	const deleted: JsonObject[] = [];
	const changed: JsonObject[] = [];

	for ( const rule of objectsAt( document, 'rules' ) ) {
		const next = withoutReferences( rule, removed );

		if ( next === null ) {
			deleted.push( rule );
		} else if ( next !== rule ) {
			changed.push( rule );
		}
	}

	return { deleted, changed };
}

/**
 * The saved example without the answers and products of a node.
 *
 * @param example Of the document.
 * @param node    That goes.
 */
function withoutAnswers( example: JsonObject, node: JsonObject ): JsonObject {
	const id = textAt( node, 'id' );
	const roles = new Set( bindingsOf( node ).map( ( { role } ) => role ) );
	const isOwn = ( path: string ) =>
		path === id || path.startsWith( `${ id }/` );

	return withMembers( example, {
		...( isObject( example.answers )
			? { answers: withoutKeys( example.answers, new Set( [ id ] ) ) }
			: {} ),
		...( Array.isArray( example.choices )
			? {
					choices: example.choices.filter(
						( choice ) =>
							! isObject( choice ) ||
							! isOwn( textAt( choice, 'path' ) )
					),
				}
			: {} ),
		...( isObject( example.bindingAttributes )
			? {
					bindingAttributes: Object.fromEntries(
						Object.entries( example.bindingAttributes ).filter(
							( [ path ] ) =>
								! roles.has( path ) && ! isOwn( path )
						)
					),
				}
			: {} ),
	} );
}

/**
 * The document without a node and without what names it: in rules, translations and the saved example.
 *
 * @param document Of the definition.
 * @param index    Of the node.
 */
export function removeNode( document: JsonObject, index: number ): JsonObject {
	const nodes = listAt( document, 'nodes' );
	const removed = objectsAt( document, 'nodes' )[ index ] ?? {};
	let next: JsonObject = {
		...document,
		nodes: withItem( nodes, index, undefined ),
	};

	const others = new Set(
		withChildren( objectsAt( next, 'nodes' ) ).map( ( node ) =>
			textAt( node, 'id' )
		)
	);

	for ( const node of withChildren( [ removed ] ) ) {
		const id = textAt( node, 'id' );

		// Another node with the same ID keeps what belongs to both.
		if ( id === '' || others.has( id ) ) {
			continue;
		}

		const keys = new Set( translationKeys( node ).keys() );
		next = withTranslations(
			withoutRuleReferences( next, { node: id } ),
			( texts ) => withoutKeys( texts, keys )
		);

		if ( isObject( next.example ) ) {
			next = { ...next, example: withoutAnswers( next.example, node ) };
		}
	}

	return next;
}

export function withNode(
	document: JsonObject,
	index: number,
	node: JsonObject
): JsonObject {
	return {
		...document,
		nodes: withItem( listAt( document, 'nodes' ), index, node ),
	};
}

/**
 * The answer at first, or the option that amounts are relative to, after an option is gone.
 *
 * @param value
 * @param option
 */
function defaultWithout(
	value: Json | undefined,
	option: string
): Json | undefined {
	if ( ! Array.isArray( value ) ) {
		return value === option ? undefined : value;
	}

	const left = value.filter( ( one ) => one !== option );
	return left.length > 0 ? left : undefined;
}

/**
 * The document without an option, also in the settings of its question, the rules and the translations.
 *
 * @param document Of the definition.
 * @param index    Of the node.
 * @param at       Of the option.
 */
export function removeOption(
	document: JsonObject,
	index: number,
	at: number
): JsonObject {
	const node = objectsAt( document, 'nodes' )[ index ] ?? {};
	const options = withItem( listAt( node, 'options' ), at, undefined );
	const option = textAt( objectsAt( node, 'options' )[ at ], 'id' );
	const isTwice = options.some(
		( other ) => isObject( other ) && other.id === option
	);
	const next = withNode( document, index, { ...node, options } );

	if ( isTwice ) {
		return next;
	}

	const id = textAt( node, 'id' );
	const keys = new Set(
		OPTION_TEXTS.map( ( text ) => `${ id }.${ option }.${ text }` )
	);
	const answers = objectAt( objectAt( next, 'example' ), 'answers' );
	const isAnswer =
		answers[ id ] === option || listAt( answers, id ).includes( option );

	const cleaned = withTranslations(
		withoutRuleReferences(
			withNode(
				isAnswer ? withMembers( next, { example: undefined } ) : next,
				index,
				withMembers( node, {
					options,
					default: defaultWithout( node.default, option ),
					relativeTo: defaultWithout( node.relativeTo, option ),
				} )
			),
			{ node: id, option }
		),
		( texts ) => withoutKeys( texts, keys )
	);

	return cleaned;
}

/**
 * The document without a product of a slot, also in the rules.
 *
 * @param document Of the definition.
 * @param index    Of the node.
 * @param at       Of the product.
 */
export function removeProduct(
	document: JsonObject,
	index: number,
	at: number
): JsonObject {
	const node = objectsAt( document, 'nodes' )[ index ] ?? {};
	const source = objectAt( node, 'source' );
	const product = concreteId( productsOf( node )[ at ] ?? {} );
	const products = withItem( listAt( source, 'products' ), at, undefined );
	const next = withNode( document, index, {
		...node,
		source: { ...source, products },
	} );

	return products.some(
		( other ) => isObject( other ) && concreteId( other ) === product
	)
		? next
		: withoutRuleReferences( next, {
				node: textAt( node, 'id' ),
				product,
			} );
}

/**
 * Give a node another type of its family. The rules that read it follow.
 *
 * @param document Of the definition.
 * @param index    Of the node.
 * @param type     New one.
 */
export function changeType(
	document: JsonObject,
	index: number,
	type: NodeType
): JsonObject {
	const node = objectsAt( document, 'nodes' )[ index ] ?? {};
	const before = typeOf( node ) ?? '';
	const next = withNode( document, index, withType( node, type ) );

	return isMultiple( before ) === isMultiple( type )
		? next
		: withRules( next, ( rule ) =>
				withAnswerCount(
					rule,
					textAt( node, 'id' ),
					isMultiple( type )
				)
			);
}

export const withRules = (
	document: JsonObject,
	change: ( rule: JsonObject ) => JsonObject
): JsonObject => ( {
	...document,
	rules: listAt( document, 'rules' ).map( ( rule ) =>
		isObject( rule ) ? change( rule ) : rule
	),
} );

/** Nodes with their translations, as they travel through the clipboard. */
export interface Clip {
	nodes: JsonObject[];
	translations: JsonObject;
}

const CLIP = 'casoware-custom-choices/nodes';

export function clipOf( document: JsonObject, index: number ): Clip {
	const node = objectsAt( document, 'nodes' )[ index ] ?? {};
	const keys = new Set(
		withChildren( [ node ] ).flatMap( ( part ) => [
			...translationKeys( part ).keys(),
		] )
	);
	const translations = Object.entries(
		objectAt( document, 'translations' )
	).flatMap( ( [ locale, texts ] ) => {
		const own = Object.entries( isObject( texts ) ? texts : {} ).filter(
			( [ key ] ) => keys.has( key )
		);
		return own.length > 0 ? [ [ locale, Object.fromEntries( own ) ] ] : [];
	} );

	return {
		nodes: [ node ],
		translations: Object.fromEntries( translations ),
	};
}

export const printClip = ( { nodes, translations }: Clip ): string =>
	printJson( { type: CLIP, nodes, translations } );

/**
 * What somebody pastes, null when it is not from this editor.
 *
 * @param text From the clipboard.
 */
export function readClip( text: string ): Clip | null {
	let data: Json;

	try {
		data = parseJson( text );
	} catch {
		return null;
	}

	return isObject( data ) &&
		data.type === CLIP &&
		listAt( data, 'nodes' ).some( isObject )
		? {
				nodes: listAt( data, 'nodes' ).filter( isObject ),
				translations: objectAt( data, 'translations' ),
			}
		: null;
}

/**
 * Nodes with new IDs for themselves, their options and roles, and the way from the old IDs to the new ones.
 *
 * @param nodes Of a document or the clipboard.
 */
function renewNodes( nodes: Json[] ): {
	nodes: Json[];
	renamed: Renamed;
	roles: Map< string, string >;
} {
	const renamed: Renamed = { nodes: new Map(), options: new Map() };
	const roles = new Map< string, string >();

	const renewBindings = ( part: JsonObject ): JsonObject =>
		Array.isArray( part.bindings )
			? {
					...part,
					bindings: part.bindings.map( ( binding ) => {
						if ( ! isObject( binding ) ) {
							return binding;
						}

						// The options of one choice may share a role, and go on doing so.
						const old = textAt( binding, 'role' );
						const role = roles.get( old ) ?? newId( 'b' );
						roles.set( old, role );
						return { ...binding, role };
					} ),
				}
			: part;

	const renew = ( node: Json ): Json => {
		if ( ! isObject( node ) ) {
			return node;
		}

		const old = textAt( node, 'id' );
		const id = newId( 'n' );
		const names = new Map< string, string >();
		const next: JsonObject = { ...renewBindings( node ), id };
		renamed.nodes.set( old, id );
		renamed.options.set( old, names );

		if ( Array.isArray( node.options ) ) {
			next.options = node.options.map( ( option ) => {
				if ( ! isObject( option ) ) {
					return option;
				}

				const name = newId( 'o' );
				names.set( textAt( option, 'id' ), name );
				return { ...renewBindings( option ), id: name };
			} );

			const newName = ( value: Json ): Json =>
				typeof value === 'string'
					? ( names.get( value ) ?? value )
					: value;

			if ( node.default !== undefined ) {
				next.default = Array.isArray( node.default )
					? node.default.map( newName )
					: newName( node.default );
			}

			if ( node.relativeTo !== undefined ) {
				next.relativeTo = newName( node.relativeTo );
			}
		}

		if ( Array.isArray( node.children ) ) {
			next.children = node.children.map( renew );
		}

		return next;
	};

	return {
		nodes: nodes.map( renew ),
		renamed,
		roles,
	};
}

/**
 * The new names of all translations of these nodes.
 *
 * @param nodes   With their old IDs.
 * @param renamed By old ID.
 */
const renamedKeys = ( nodes: JsonObject[], renamed: Renamed ) =>
	new Map(
		withChildren( nodes ).flatMap( ( node ) => {
			const id = textAt( node, 'id' );
			return [
				...translationKeys(
					node,
					renamed.nodes.get( id ),
					renamed.options.get( id )
				),
			];
		} )
	);

/**
 * Put copied nodes into a document, with new IDs for everything in them.
 *
 * @param document Of the definition.
 * @param index    Where the first one goes.
 * @param clip     See clipOf().
 */
export function pasteNodes(
	document: JsonObject,
	index: number,
	clip: Clip
): JsonObject {
	const { nodes, renamed } = renewNodes( clip.nodes );
	const keys = renamedKeys( clip.nodes, renamed );
	const translations = { ...objectAt( document, 'translations' ) };

	for ( const [ locale, texts ] of Object.entries( clip.translations ) ) {
		const own = Object.entries( isObject( texts ) ? texts : {} ).flatMap(
			( [ key, text ] ) => {
				const name = keys.get( key );
				return name === undefined ? [] : [ [ name, text ] ];
			}
		);

		if ( own.length > 0 ) {
			translations[ locale ] = {
				...objectAt( translations, locale ),
				...Object.fromEntries( own ),
			};
		}
	}

	return withMembers( document, {
		nodes: nodes.reduce< Json[] >(
			( list, node, at ) => insertItem( list, index + at, node ),
			listAt( document, 'nodes' )
		),
		translations:
			Object.keys( translations ).length > 0
				? translations
				: document.translations,
	} );
}

/**
 * The saved example with the new IDs.
 *
 * @param example       Of the document.
 * @param names         See renewNodes().
 * @param names.renamed
 * @param names.roles
 * @param revision      Of the copy.
 */
function renameExample(
	example: JsonObject,
	{
		renamed,
		roles,
	}: Pick< ReturnType< typeof renewNodes >, 'renamed' | 'roles' >,
	revision: string
): JsonObject {
	const rename = ( path: string ) =>
		path
			.split( '/' )
			.map(
				( part ) =>
					renamed.nodes.get( part ) ?? roles.get( part ) ?? part
			)
			.join( '/' );
	const renameAnswers = ( answers: JsonObject ) =>
		Object.fromEntries(
			Object.entries( answers ).map( ( [ node, answer ] ) => {
				const options = renamed.options.get( node );
				const renameOption = ( value: Json ) =>
					typeof value === 'string'
						? ( options?.get( value ) ?? value )
						: value;
				return [
					rename( node ),
					Array.isArray( answer )
						? answer.map( renameOption )
						: renameOption( answer ),
				];
			} )
		);
	const withAnswers = ( part: JsonObject ) =>
		isObject( part.answers )
			? { ...part, answers: renameAnswers( part.answers ) }
			: part;

	return withMembers( withAnswers( example ), {
		definitionRevision: revision,
		...( Array.isArray( example.choices )
			? {
					choices: example.choices.map( ( choice ) =>
						isObject( choice )
							? {
									...withAnswers( choice ),
									path: rename( textAt( choice, 'path' ) ),
								}
							: choice
					),
				}
			: {} ),
		...( isObject( example.bindingAttributes )
			? {
					bindingAttributes: Object.fromEntries(
						Object.entries( example.bindingAttributes ).map(
							( [ path, attributes ] ) => [
								rename( path ),
								attributes,
							]
						)
					),
				}
			: {} ),
	} );
}

/**
 * The same definition under another ID, with new IDs for its nodes, options, roles and rules, so that both can be in
 * force for one product.
 *
 * @param document Of the definition.
 */
export function copyDocument( document: JsonObject ): JsonObject {
	const id = newId( 'd' );
	const { nodes, ...names } = renewNodes( listAt( document, 'nodes' ) );
	const keys = renamedKeys( objectsAt( document, 'nodes' ), names.renamed );
	const next = withRules( document, ( rule ) => {
		const name = newId( 'r' );
		const old = `rules.${ textAt( rule, 'id' ) }.reason`;
		keys.set( old, `rules.${ name }.reason` );
		return { ...withNewNames( rule, names.renamed ), id: name };
	} );
	const copy = withTranslations( { ...next, nodes, id }, ( texts ) =>
		Object.fromEntries(
			Object.entries( texts ).map( ( [ key, text ] ) => [
				keys.get( key ) ?? key,
				text,
			] )
		)
	);

	return withMembers( copy, {
		revision: 1,
		...( isObject( document.example )
			? { example: renameExample( document.example, names, `${ id }@1` ) }
			: {} ),
	} );
}
