import {
	isObject,
	type Json,
	type JsonObject,
	listAt,
	numberAt,
	objectAt,
	objectsAt,
	textAt,
} from '../model/json';
import { familyOf, isMultiple, offersProducts, typeOf } from '../model/nodes';

/** A product of the shop as the form shows it. */
export interface Offered {
	productId: number;
	variationId: number | null;
	name: string;
	/** Attributes that the shopper has to choose, with their values. */
	ask: Record< string, string[] >;
	/** Price of one with this choice. */
	unitAmount: number | null;
	/** Price of one alone, null when nobody can buy it alone. Only for products to choose. */
	aloneAmount?: number | null;
	available: boolean;
	enabled?: boolean;
	reason?: string;
	role?: string;
}

/** A control of the form route. */
export interface FormControl {
	path: string;
	node: string;
	kind: string;
	type: string | null;
	visible: boolean;
	label?: string;
	help?: string;
	enabled?: boolean;
	required?: boolean;
	reason?: string;
	content?: string;
	multiple?: boolean;
	link?: string;
	options?: {
		id: string;
		label: string;
		enabled: boolean;
		reason: string;
		products: Offered[];
	}[];
	products?: Offered[];
	units?: { min: number; max: number; step: number; default: number };
	/** Of a box: how many items it takes, and how many are in it. */
	fill?: { min: number; max: number };
	filled?: number;
	select?: { min: number; max: number };
}

export interface Choice {
	path: string;
	productId: number;
	variationId?: number;
	attributes?: Record< string, string >;
	units: number;
	independent?: boolean;
	answers?: Record< string, Json >;
}

/** What somebody tries in the preview. */
export interface Trial {
	/** By node ID. Null for an answer that was taken back, so that the default does not return. */
	answers: Record< string, Json >;
	choices: Choice[];
	/** By the path of the product that an answer adds. */
	bindingAttributes: Record< string, Record< string, string > >;
}

export const newTrial = (): Trial => ( {
	answers: {},
	choices: [],
	bindingAttributes: {},
} );

/**
 * A trial from the example that the definition has.
 *
 * @param example Of the document.
 */
export const trialOf = ( example: JsonObject ): Trial => ( {
	answers: { ...objectAt( example, 'answers' ) },
	choices: objectsAt( example, 'choices' ).map(
		( choice ) => choice as unknown as Choice
	),
	bindingAttributes: objectAt(
		example,
		'bindingAttributes'
	) as unknown as Trial[ 'bindingAttributes' ],
} );

/**
 * Whether an answer still fits the node, which can have been edited since.
 *
 * @param node
 * @param answer
 */
function fits( node: JsonObject, answer: Json ): boolean {
	const type = typeOf( node ) ?? '';

	switch ( familyOf( type ) ) {
		case 'toggle':
			return typeof answer === 'boolean';
		case 'choice': {
			const options = objectsAt( node, 'options' ).map(
				( { id } ) => id
			);
			return isMultiple( type )
				? Array.isArray( answer ) &&
						answer.every( ( one ) => options.includes( one ) )
				: typeof answer === 'string' && options.includes( answer );
		}
		case 'text':
		case 'number':
			return typeof answer === 'string';
		default:
			return false;
	}
}

/**
 * What the server is asked: the answers of the trial, and the defaults of what is untouched.
 *
 * @param trial
 * @param document The draft.
 * @param gone     Whether a node was once in the draft and is not any more.
 */
export function selectionOf(
	trial: Trial,
	document: JsonObject,
	gone: ( id: string ) => boolean
): Trial {
	const nodes = objectsAt( document, 'nodes' );
	const own = new Map(
		nodes.map( ( node ) => [ textAt( node, 'id' ), node ] )
	);
	const answers: Record< string, Json > = {};

	for ( const [ id, node ] of own ) {
		const now = id in trial.answers ? trial.answers[ id ] : node.default;

		if ( now !== undefined && now !== null && fits( node, now ) ) {
			answers[ id ] = now;
		}
	}

	for ( const [ id, answer ] of Object.entries( trial.answers ) ) {
		if ( ! own.has( id ) && ! gone( id ) && answer !== null ) {
			answers[ id ] = answer;
		}
	}

	const choices = trial.choices.filter( ( { path } ) => {
		const [ id = '' ] = path.split( '/' );
		const node = own.get( id );
		return node
			? offersProducts( typeOf( node ) ) || ! typeOf( node )
			: ! gone( id );
	} );

	return { ...trial, answers, choices };
}

/**
 * The trial without the answers that rules have ruled out, as the form of the shop does it.
 *
 * @param trial
 * @param paths Of controls that are hidden or disabled.
 */
export function withoutAnswers( trial: Trial, paths: string[] ): Trial {
	return {
		...trial,
		answers: {
			...trial.answers,
			...Object.fromEntries(
				paths
					.filter( ( path ) => ! path.includes( '/' ) )
					.map( ( path ) => [ path, null ] )
			),
		},
		choices: trial.choices
			.filter(
				( { path } ) =>
					! paths.includes( path ) &&
					! paths.includes( path.split( '/' )[ 0 ] ?? '' )
			)
			.map( ( choice ) => {
				const answers = Object.entries( choice.answers ?? {} ).filter(
					( [ id ] ) => ! paths.includes( `${ choice.path }/${ id }` )
				);
				return choice.answers
					? { ...choice, answers: Object.fromEntries( answers ) }
					: choice;
			} ),
	};
}

const keyOf = ( { productId, variationId }: Offered ) =>
	variationId ? `${ productId }-${ variationId }` : String( productId );

/**
 * The choice of a product as the shopper starts with it.
 *
 * @param control          That offers it.
 * @param control.path
 * @param control.multiple
 * @param control.units
 * @param product
 */
export const firstChoice = (
	{ path, multiple, units }: FormControl,
	product: Offered
): Choice => ( {
	path: multiple ? `${ path }/${ keyOf( product ) }` : path,
	productId: product.productId,
	...( product.variationId ? { variationId: product.variationId } : {} ),
	units: units?.default ?? 1,
} );

/**
 * The trial with the products that every shopper has to take, which the form of the shop chooses by itself.
 *
 * @param trial
 * @param form  Of the last answer.
 */
export function withForced( trial: Trial, form: FormControl[] ): Trial {
	const forced = form.filter(
		( { path, kind, visible, enabled, required, products = [], select } ) =>
			kind === 'slot' &&
			visible &&
			enabled &&
			required &&
			products.length > 0 &&
			products.length <= Math.max( 1, select?.min ?? 1 ) &&
			products.every(
				( product ) => product.enabled && product.available
			) &&
			! trial.choices.some(
				( choice ) =>
					choice.path === path ||
					choice.path.startsWith( `${ path }/` )
			)
	);

	return forced.length === 0
		? trial
		: {
				...trial,
				choices: [
					...trial.choices,
					...forced.flatMap( ( control ) =>
						( control.products ?? [] ).map( ( product ) =>
							firstChoice( control, product )
						)
					),
				],
			};
}

/**
 * A selection that the definition can keep as its example.
 *
 * @param document
 * @param selection
 * @param host
 * @param host.hostId
 * @param host.variationId
 * @param host.attributes
 * @param host.quantity
 */
export function exampleOf(
	document: JsonObject,
	selection: Trial,
	host: {
		hostId: number;
		variationId?: number;
		attributes: Record< string, string >;
		quantity: number;
	}
): JsonObject {
	const own = new Set(
		listAt( document, 'nodes' )
			.filter( isObject )
			.map( ( node ) => textAt( node, 'id' ) )
	);
	const { hostId, variationId, attributes, quantity } = host;

	return {
		hostId,
		...( variationId ? { variationId } : {} ),
		...( Object.keys( attributes ).length > 0 ? { attributes } : {} ),
		quantity,
		definitionRevision: `${ textAt( document, 'id' ) }@${
			numberAt( document, 'revision' ) ?? 1
		}`,
		answers: Object.fromEntries(
			Object.entries( selection.answers ).filter( ( [ id ] ) =>
				own.has( id )
			)
		),
		choices: selection.choices
			.filter( ( { path } ) => own.has( path.split( '/' )[ 0 ] ?? '' ) )
			.map( ( choice ) => choice as unknown as JsonObject ),
		...( Object.keys( selection.bindingAttributes ).length > 0
			? { bindingAttributes: selection.bindingAttributes }
			: {} ),
	};
}
