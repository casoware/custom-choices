/** Version of the DOM events that the configurator element emits. */
export const EVENT_VERSION = 1;

/**
 * Tell listeners that each configurator under `root` has been enhanced.
 *
 * @param root Node to search.
 */
export function announceReady( root: ParentNode ): void {
	for ( const element of root.querySelectorAll(
		'[data-cwchoice-configurator]'
	) ) {
		element.dispatchEvent(
			new CustomEvent( 'cwchoice:ready', {
				bubbles: true,
				detail: { version: EVENT_VERSION },
			} )
		);
	}
}
