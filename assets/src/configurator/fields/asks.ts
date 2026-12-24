type Input = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;

const SCOPE = '.cwchoice-product, [data-cwchoice-control]';

/**
 * The attributes of a product that comes with an answer, such as its color, are open while that answer is given and
 * closed otherwise. What is closed is not sent. An answer can be one of several options.
 *
 * @param fields All controls.
 */
export function openAsks( fields: ParentNode ): void {
	for ( const group of fields.querySelectorAll< HTMLFieldSetElement >(
		'[data-cwchoice-for]'
	) ) {
		const key = group.dataset.cwchoiceFor ?? '';
		const scope = group.closest( SCOPE );
		const inputs = [
			...( scope?.querySelectorAll< Input >( '[data-cwchoice-input]' ) ??
				[] ),
		];
		// Questions about a chosen product have inputs of their own.
		const isChosen = inputs.some(
			( input ) => input.closest( SCOPE ) === scope && has( input, key )
		);

		group.hidden = ! isChosen;
		group.disabled = ! isChosen;
	}
}

/**
 * @param input
 * @param key   Value of an option, `*` for any answer, `+` for a number other than zero.
 */
function has( input: Input, key: string ): boolean {
	if ( input instanceof HTMLSelectElement ) {
		return [ ...input.selectedOptions ].some(
			( { value } ) => value === key
		);
	}

	if ( input.type === 'checkbox' || input.type === 'radio' ) {
		return ( input as HTMLInputElement ).checked && input.value === key;
	}

	return key === '+'
		? /[1-9]/.test( input.value )
		: key === '*' && input.value.trim() !== '';
}
