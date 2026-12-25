/**
 * The number of items in each box, while the shopper fills it.
 *
 * @param fields All controls.
 */
export function countBoxes( fields: ParentNode ): void {
	for ( const count of fields.querySelectorAll< HTMLElement >(
		'[data-cwchoice-count]'
	) ) {
		const items = [
			...( count
				.closest( '[data-cwchoice-control]' )
				?.querySelectorAll( ':scope > .cwchoice-product' ) ?? [] ),
		].reduce( ( sum, product ) => sum + itemsOf( product ), 0 );
		const text = ( count.dataset.cwchoiceCount ?? '' ).replace(
			'%s',
			String( items )
		);

		if ( count.textContent !== text ) {
			count.textContent = text;
		}
	}
}

/**
 * What to tell about the box that something is part of; empty when it is in none.
 *
 * @param place Where the shopper is.
 */
export const countAt = ( place: Node | null ): string =>
	( place instanceof Element ? place : place?.parentElement )
		?.closest( '[data-cwchoice-control]' )
		?.querySelector( ':scope > [data-cwchoice-count]' )?.textContent ?? '';

/**
 * Whoever enters a number for a product wants it in the box.
 *
 * @param target Of an input event.
 */
export function takeCounted( target: EventTarget | null ): void {
	const product =
		target instanceof HTMLInputElement &&
		target.type === 'number' &&
		target.closest( '.cwchoice-product' );
	const isInBox =
		product && product.parentElement?.querySelector( BOX ) !== null;
	const box = isInBox && checkboxOf( product );

	if (
		box &&
		! box.checked &&
		! box.disabled &&
		Number( target.value ) > 0
	) {
		box.checked = true;
	}
}

const BOX = ':scope > [data-cwchoice-count]';

const checkboxOf = ( product: Element ) =>
	product.querySelector< HTMLInputElement >(
		':scope > label > [data-cwchoice-input]'
	);

function itemsOf( product: Element ): number {
	const units = product.querySelector< HTMLInputElement >(
		'input[name$="[units]"]'
	);

	return checkboxOf( product )?.checked ? Number( units?.value ?? 0 ) : 0;
}
