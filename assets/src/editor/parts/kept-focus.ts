const CONTROLS =
	'h2[tabindex], a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), summary';

/** Where an element was: the elements around it, each with its position, from the inside out. */
type Trail = [ around: Element, index: number ][];

function trailOf( element: Element ): Trail {
	const trail: Trail = [];
	let child = element;

	for (
		let around = child.parentElement;
		around && around !== child.ownerDocument.body;
		around = child.parentElement
	) {
		trail.push( [ around, [ ...around.children ].indexOf( child ) ] );
		child = around;
	}

	return trail;
}

const controlIn = ( place: Element ): HTMLElement | undefined =>
	[
		...( place.matches( CONTROLS ) ? [ place ] : [] ),
		...place.querySelectorAll( CONTROLS ),
	].find(
		( element ): element is HTMLElement =>
			element instanceof HTMLElement &&
			element.getClientRects().length > 0
	);

/**
 * What took the place of an element that is gone, or else what stands before it.
 *
 * @param trail
 */
function nearest( trail: Trail ): HTMLElement | undefined {
	for ( const [ around, index ] of trail ) {
		if ( around.isConnected ) {
			const children = [ ...around.children ];

			for ( const place of [
				...children.slice( index ),
				...children.slice( 0, index ).reverse(),
			] ) {
				const control = controlIn( place );

				if ( control ) {
					return control;
				}
			}
		}
	}

	return undefined;
}

/**
 * Whoever deletes something with the keyboard goes on beside it. Without this, the browser drops the focus together
 * with the button, and the next Tab starts at the top of the page.
 *
 * @param root The screen. Its dialogs are elsewhere on the page.
 */
export function keepFocus( root: Element ): void {
	const page = root.ownerDocument;
	let last: Element | null = null;
	let inScreen: Trail = [];
	let inDialog: Trail = [];

	page.addEventListener( 'focusin', ( { target } ) => {
		last = target instanceof Element ? target : null;

		if ( last && root.contains( last ) ) {
			inScreen = trailOf( last );
			inDialog = [];
		} else if ( last?.closest( '[role="dialog"]' ) ) {
			inDialog = trailOf( last );
		} else {
			last = null;
		}
	} );
	page.addEventListener( 'focusout', ( { target } ) =>
		// A click beside everything takes the focus away on purpose.
		requestAnimationFrame( () => {
			if ( last === target && last?.isConnected ) {
				last = null;
			}
		} )
	);

	// Whatever moves the focus on purpose has done so by the next frame.
	new MutationObserver( () => {
		if ( last && ! last.isConnected ) {
			requestAnimationFrame( () => {
				if ( last?.isConnected === false ) {
					last = null;

					if ( page.activeElement === page.body ) {
						nearest( [ ...inDialog, ...inScreen ] )?.focus();
					}
				}
			} );
		}
	} ).observe( page.body, { childList: true, subtree: true } );
}
