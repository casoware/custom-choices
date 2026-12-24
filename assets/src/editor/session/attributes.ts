import type { JsonObject } from '../model/json';

/** An attribute in which the variations of a product differ. */
export interface ProductAttribute {
	/** The name in a definition, such as `pa_finish`. */
	axis: string;
	name: string;
	/** Of a variation, as a definition stores it. Null when it is open, and for a product with variations. */
	value: string | null;
	/** Whether it belongs to a variation that is open for every value. */
	isOpen: boolean;
	/** Every allowed value, or only the one of the variation. */
	values: { value: string; name: string }[];
}

/**
 * Values that a variation has, by the name of the attribute in a definition.
 *
 * @param attributes Of the variation.
 */
export const settledValues = (
	attributes: readonly ProductAttribute[]
): Record< string, string > =>
	Object.fromEntries(
		attributes.flatMap( ( { axis, value } ) =>
			value === null ? [] : [ [ axis, value ] ]
		)
	);

/**
 * The attributes that a definition stores for a variation: every one that it has, and a question for each open one.
 *
 * @param attributes Of the variation.
 */
export const storedAttributes = (
	attributes: readonly ProductAttribute[]
): JsonObject =>
	Object.fromEntries(
		attributes.map( ( { axis, value } ) => [
			axis,
			value ?? { ask: true },
		] )
	);
