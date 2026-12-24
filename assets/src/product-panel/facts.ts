import type { Change, Facts } from './consequences';

type Field = HTMLInputElement | HTMLSelectElement;

/** Which value of a field is meant: the one that the page came with, or the one that is there now. */
type When = 'before' | 'after';

const fieldIn = ( root: ParentNode, name: string ): Field | null =>
	root.querySelector< Field >( `[name="${ CSS.escape( name ) }"]` );

function textOf( field: Field | null, when: When ): string {
	if ( ! field ) {
		return '';
	}

	if ( when === 'after' ) {
		return field.value.trim();
	}

	if ( field instanceof HTMLSelectElement ) {
		const chosen = [ ...field.options ].find(
			( { defaultSelected } ) => defaultSelected
		);
		return ( chosen ?? field.options[ 0 ] )?.value ?? '';
	}

	return field.defaultValue.trim();
}

function isOn( field: Field | null, when: When ): boolean {
	return (
		field instanceof HTMLInputElement &&
		( when === 'after' ? field.checked : field.defaultChecked )
	);
}

const both = ( read: ( when: When ) => Facts ): Change => ( {
	before: read( 'before' ),
	after: read( 'after' ),
} );

/**
 * What the form says about the product.
 *
 * @param form
 */
export const productChange = ( form: HTMLFormElement ): Change =>
	both( ( when ) => ( {
		mode: textOf( fieldIn( form, 'cwchoice_sales_mode' ), when ),
		isPublished: isPublished( form, when ),
		hasPrice: textOf( fieldIn( form, '_regular_price' ), when ) !== '',
		hasSku: textOf( fieldIn( form, '_sku' ), when ) !== '',
		type: textOf( fieldIn( form, 'product-type' ), when ),
		countsStock: isOn( fieldIn( form, '_manage_stock' ), when ),
		isGone: false,
	} ) );

function isPublished( form: HTMLFormElement, when: When ): boolean {
	if ( when === 'before' ) {
		return (
			textOf( fieldIn( form, 'original_post_status' ), 'after' ) ===
			'publish'
		);
	}

	return (
		textOf( fieldIn( form, 'post_status' ), 'after' ) === 'publish' &&
		form.querySelector< HTMLInputElement >( '[name="visibility"]:checked' )
			?.value !== 'private'
	);
}

/**
 * What the form says about its variations. Only those on the screen can have changed.
 *
 * @param form
 * @return By ID.
 */
export function variationChanges(
	form: HTMLFormElement
): Map< number, Change > {
	const found = new Map< number, Change >();

	for ( const field of form.querySelectorAll< HTMLInputElement >(
		'[name^="variable_post_id["]'
	) ) {
		const index = field.name.slice( 'variable_post_id'.length );
		const at = ( name: string ) =>
			fieldIn( form, `variable_${ name }${ index }` );
		found.set(
			Number( field.value ),
			both( ( when ) => ( {
				mode: textOf( at( 'cwchoice_sales_mode' ), when ),
				isPublished: isOn( at( 'enabled' ), when ),
				hasPrice: textOf( at( 'regular_price' ), when ) !== '',
				hasSku: textOf( at( 'sku' ), when ) !== '',
				type: 'variation',
				countsStock: isOn( at( 'manage_stock' ), when ),
				isGone: false,
			} ) )
		);
	}

	return found;
}

export const unchanged = ( { before }: Change ): Change => ( {
	before,
	after: before,
} );

export const gone = ( { before }: Change ): Change => ( {
	before,
	after: { ...before, isGone: true },
} );
