/** Frames in which the blocks have to show a change of the cart. */
const PATIENCE = 120;

function isLost(): boolean {
	const { activeElement } = document;
	return ! activeElement || activeElement === document.body;
}

/**
 * Move the focus once the blocks show what changed. When the shopper went on in the meantime, it stays there.
 *
 * @param isShown Whether the page is up to date.
 * @param find    The place for the focus.
 */
export function refocus(
	isShown: () => boolean,
	find: () => HTMLElement | null | undefined
): void {
	let frames = 0;

	const attempt = () => {
		const target = isShown() && isLost() ? find() : null;

		if ( target ) {
			target.focus();
		}

		// What had the focus can go a moment after the change was shown.
		if ( ++frames < PATIENCE && ( ! isShown() || isLost() ) ) {
			window.requestAnimationFrame( attempt );
		}
	};

	window.requestAnimationFrame( attempt );
}

const isVisible = ( element: HTMLElement ) => element.offsetParent !== null;

/**
 * The link to the choices of a group, which every group has.
 *
 * @param group ID.
 */
export const editLink = ( group: string ) =>
	[
		...document.querySelectorAll< HTMLElement >(
			`a.cwchoice-edit[href*="${ CSS.escape( group ) }"]`
		),
	].find( isVisible );

/** The rows of the Cart block that are shown. They take the focus. */
const rows = () =>
	[
		...document.querySelectorAll< HTMLElement >( '[data-cart-item-key]' ),
	].filter( isVisible );

/**
 * The keys of the rows as they are shown.
 */
export const shownKeys = () =>
	rows().map( ( row ) => row.dataset.cartItemKey as string );

/**
 * The row that took the place of others, or the last one.
 *
 * @param before Keys of the rows before.
 * @param gone   Keys that are not there any more.
 */
export function rowInPlaceOf(
	before: string[],
	gone: Set< string >
): HTMLElement | undefined {
	const first = before.findIndex( ( key ) => gone.has( key ) );
	const now = rows();
	return now[ Math.min( first, now.length - 1 ) ];
}
