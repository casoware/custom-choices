/**
 * How many units of a part come back with units of the main product.
 *
 * @param returned Units of the main product.
 * @param left     Units of it that were not returned yet.
 * @param each     Units of the part in each of them.
 * @param partLeft Units of the part that were not returned yet.
 */
export function unitsWith(
	returned: number,
	left: number,
	each: number,
	partLeft: number
): number {
	return returned > 0 && returned >= left
		? partLeft
		: Math.min( partLeft, Math.max( 0, returned ) * each );
}
