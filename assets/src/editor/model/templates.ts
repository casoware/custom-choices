import { newId } from './ids';
import type { JsonObject } from './json';
import { newNode } from './nodes';

const TEMPLATES = [ 'fields', 'accessories', 'kit', 'box' ] as const;

export type Template = ( typeof TEMPLATES )[ number ];

export const isTemplate = ( name: string | null ): name is Template =>
	( TEMPLATES as readonly ( string | null )[] ).includes( name );

/** A part that every kit has: the shopper takes one of the products, at no charge, and gets it fitted. */
const kitPart = (): JsonObject => ( {
	...newNode( 'slot' ),
	required: true,
	select: { min: 1, max: 1 },
	units: { per: 'host', min: 1, max: 1, step: 1, default: 1 },
	price: { mode: 'included' },
	fulfillment: 'installed',
} );

/** What the shopper picks goes into the box, so that it counts for the weight. */
const boxContents = (): JsonObject => ( {
	...newNode( 'box' ),
	fulfillment: 'installed',
} );

/** One package that weighs what is in it. The product of a kit seldom has a weight of its own. */
const kitPackage = (): JsonObject => ( {
	mode: 'assembled',
	weight: 'tare_plus_parts',
	tareGrams: 0,
} );

const NODES: Record< Template, () => JsonObject[] > = {
	fields: () => [],
	accessories: () => [ newNode( 'slot' ) ],
	kit: () => [ kitPart() ],
	box: () => [ boxContents() ],
};

/**
 * A new definition. It is stored with the first change.
 *
 * @param template What the merchant wants to do.
 * @param product  For which product; 0 to choose later.
 */
export function newDocument( template: Template, product = 0 ): JsonObject {
	const isKit = template === 'kit' || template === 'box';

	return {
		schemaVersion: 1,
		id: newId( 'd' ),
		revision: 1,
		preset: isKit ? 'kit' : template,
		targets: {
			include: product > 0 ? [ { productId: product } ] : [],
			exclude: [],
		},
		nodes: NODES[ template ](),
		...( isKit ? { package: kitPackage() } : {} ),
		rules: [],
	};
}
