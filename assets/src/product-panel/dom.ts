type Child = Node | string | false | null | undefined;

/**
 * An element with its attributes and content. Text stays text.
 *
 * @param tag
 * @param attributes Those that are false or undefined are left out.
 * @param children
 */
export function element< K extends keyof HTMLElementTagNameMap >(
	tag: K,
	attributes: Record< string, string | boolean | undefined > = {},
	...children: Child[]
): HTMLElementTagNameMap[ K ] {
	const made = document.createElement( tag );

	for ( const [ name, value ] of Object.entries( attributes ) ) {
		if ( value !== undefined && value !== false ) {
			made.setAttribute( name, value === true ? '' : value );
		}
	}

	made.append(
		...children.filter(
			( child ): child is Node | string =>
				child !== false && child !== null && child !== undefined
		)
	);
	return made;
}

export function button(
	label: string,
	onClick: () => void,
	className = 'button'
): HTMLButtonElement {
	const made = element(
		'button',
		{ type: 'button', class: className },
		label
	);
	made.addEventListener( 'click', onClick );
	return made;
}

let count = 0;

/**
 * A dialog over the page. The browser keeps the focus inside, closes it with Escape and returns the focus.
 *
 * @param title
 * @param content
 */
export function openDialog(
	title: string,
	...content: Node[]
): HTMLDialogElement {
	const id = `cwchoice-dialog-${ ++count }`;
	const dialog = element(
		'dialog',
		{ class: 'cwchoice-dialog', 'aria-labelledby': id },
		element( 'h2', { id }, title ),
		...content
	);
	dialog.addEventListener( 'close', () => dialog.remove() );
	document.body.append( dialog );
	dialog.showModal();
	return dialog;
}
