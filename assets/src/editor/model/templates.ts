import { newId } from './ids';
import type { JsonObject } from './json';
import { newNode } from './nodes';

export type Template = 'fields' | 'accessories';

export const isTemplate = ( name: string | null ): name is Template =>
	name === 'fields' || name === 'accessories';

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
		preset: template,
		targets: {
			include: product > 0 ? [ { productId: product } ] : [],
			exclude: [],
		},
		nodes: template === 'accessories' ? [ newNode( 'slot' ) ] : [],
		rules: [],
	};
}
