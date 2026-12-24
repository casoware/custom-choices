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
 */
export function newDocument( template: Template ): JsonObject {
	return {
		schemaVersion: 1,
		id: newId( 'd' ),
		revision: 1,
		preset: template,
		targets: { include: [], exclude: [] },
		nodes: template === 'accessories' ? [ newNode( 'slot' ) ] : [],
		rules: [],
	};
}
