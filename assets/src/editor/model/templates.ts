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

const NODES: Record< Template, () => JsonObject[] > = {
	fields: () => [],
	accessories: () => [ newNode( 'slot' ) ],
	kit: () => [ kitPart() ],
	box: () => [ newNode( 'box' ) ],
};

/**
 * A new definition. It is stored with the first change.
 *
 * @param template What the merchant wants to do.
 * @param product  For which product; 0 to choose later.
 */
export function newDocument( template: Template, product = 0 ): JsonObject {
	return {
		schemaVersion: 1,
		id: newId( 'd' ),
		revision: 1,
		preset: template === 'box' ? 'kit' : template,
		targets: {
			include: product > 0 ? [ { productId: product } ] : [],
			exclude: [],
		},
		nodes: NODES[ template ](),
		rules: [],
	};
}
