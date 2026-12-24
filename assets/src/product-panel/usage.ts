import {
	cloneDefinition,
	type DefinitionHead,
	queryOf,
	readDefinition,
	request,
	saveDefinition,
} from '../editor/session/api';
import {
	isObject,
	type JsonObject,
	objectAt,
	objectsAt,
	parseJson,
	printJson,
	withMembers,
} from '../editor/model/json';

interface Since {
	inDraft: boolean;
	inPublished: boolean;
}

export interface Place extends Since {
	label: string;
	optionLabel: string;
	variationId: number | null;
	name: string;
	priceText: string;
	link: string;
	linkText: string;
}

export interface Reach extends Since {
	name: string;
	target: { productId?: number; variationId?: number };
}

export interface UsageItem extends DefinitionHead {
	editUrl: string;
	/** For which products the definition is. */
	targets: string[];
	places: Place[];
	hasMorePlaces: boolean;
	reachedBy: Reach[];
}

export interface UsageAnswer {
	items: UsageItem[];
	total: number;
	pages: number;
}

/** Whether the product is a part in the definitions, or gets choices from them. */
export type Role = 'component' | 'host';

/** The most that the server gives at once. */
const MOST = 100;

export const readUsage = (
	productId: number,
	role: Role,
	page = 1,
	perPage = 20
) =>
	request< UsageAnswer >(
		`casoware-custom-choices/v1/products/${ productId }/usage${ queryOf( {
			role,
			page,
			perPage,
		} ) }`
	);

/** What a definition says about a product by its ID alone. */
export type Mention = 'included' | 'excluded' | 'none';

export function mentionOf( document: JsonObject, productId: number ): Mention {
	const targets = objectAt( document, 'targets' );
	const names = ( list: string ) =>
		objectsAt( targets, list ).some(
			( target ) =>
				target.productId === productId &&
				Object.keys( target ).length === 1
		);

	if ( names( 'exclude' ) ) {
		return 'excluded';
	}

	return names( 'include' ) ? 'included' : 'none';
}

/**
 * The document with one more product.
 *
 * @param document
 * @param productId
 */
export const withProduct = (
	document: JsonObject,
	productId: number
): JsonObject => {
	const targets = objectAt( document, 'targets' );
	return withMembers( document, {
		targets: withMembers( targets, {
			include: [ ...objectsAt( targets, 'include' ), { productId } ],
		} ),
	} );
};

/**
 * The document for one product and no other.
 *
 * @param document
 * @param productId
 */
export const onlyFor = (
	document: JsonObject,
	productId: number
): JsonObject =>
	withMembers( document, {
		targets: { include: [ { productId } ], exclude: [] },
	} );

/**
 * What is stored, or null when it cannot be read.
 *
 * @param text
 */
function read( text: string ): JsonObject | null {
	try {
		const document = parseJson( text );
		return isObject( document ) ? document : null;
	} catch {
		return null;
	}
}

export type Attached = Mention | 'hidden' | 'damaged';

/**
 * Add the product to the draft of a definition.
 *
 * @param key
 * @param productId
 * @return What the draft said before: with `none` it was added. `hidden` when it was added, and something else in the
 * definition still leaves the product out.
 */
export async function attach(
	key: string,
	productId: number
): Promise< Attached > {
	const stored = await readDefinition( key );
	const document = read( stored.document );

	if ( ! document ) {
		return 'damaged';
	}

	const before = mentionOf( document, productId );

	if ( before !== 'none' ) {
		return before;
	}

	await saveDefinition(
		key,
		stored.title,
		printJson( withProduct( document, productId ) ),
		stored.lockVersion
	);

	for ( let page = 1; ; page++ ) {
		const { items, pages } = await readUsage(
			productId,
			'host',
			page,
			MOST
		);

		if (
			items.some(
				( item ) =>
					item.key === key &&
					item.reachedBy.some( ( { inDraft } ) => inDraft )
			)
		) {
			return 'none';
		}

		if ( page >= pages ) {
			return 'hidden';
		}
	}
}

/**
 * Copy a definition for this product alone.
 *
 * @param key
 * @param title     Of the copy.
 * @param productId
 * @return Its key.
 */
export async function copyFor(
	key: string,
	title: string,
	productId: number
): Promise< string > {
	const copy = await cloneDefinition( key, title );
	const document = read( copy.document );

	// The editor shows a draft that cannot be read as it is.
	if ( document ) {
		await saveDefinition(
			copy.key,
			copy.title,
			printJson( onlyFor( document, productId ) ),
			copy.lockVersion
		);
	}

	return copy.key;
}
