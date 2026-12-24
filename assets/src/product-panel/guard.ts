import { __, sprintf } from '@wordpress/i18n';
import { type Consequence, consequencesOf, type Reason } from './consequences';
import { button, element, openDialog } from './dom';
import { gone, productChange, unchanged, variationChanges } from './facts';
import { settings } from './settings';

/**
 * Asks before the form does something that a published definition suffers from. It listens before WordPress and
 * WooCommerce do, and repeats the event when the answer is yes, so that everything goes on as without it.
 *
 * @param form
 */
export function guardForm( form: HTMLFormElement ): void {
	const { uses } = settings;

	if ( uses.parts.length + uses.hosts.length === 0 ) {
		return;
	}

	/** An event that was answered with yes and is on its way again. */
	let isAllowed = false;

	const ask = (
		event: Event,
		found: Consequence[],
		label: string,
		repeat: () => void
	) => {
		if ( isAllowed || found.length === 0 ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();
		warn( found, uses.more, label, () => {
			isAllowed = true;

			try {
				repeat();
			} finally {
				isAllowed = false;
			}
		} );
	};

	document.addEventListener(
		'submit',
		( event ) => {
			if ( event.target === form ) {
				const { submitter } = event;
				ask(
					event,
					consequencesOf(
						uses,
						productChange( form ),
						variationChanges( form )
					),
					__( 'Save anyway', 'casoware-custom-choices' ),
					() => form.requestSubmit( submitter )
				);
			}
		},
		true
	);

	document.addEventListener(
		'click',
		( event ) => {
			const at = ( selector: string ) =>
				event.target instanceof Element
					? event.target.closest< HTMLElement >( selector )
					: null;
			const trash = at( '#delete-action a.submitdelete' );
			const save = at(
				'#variable_product_options .save-variation-changes'
			);
			const remove = at( '#variable_product_options .remove_variation' );

			if ( trash ) {
				ask(
					event,
					consequencesOf(
						uses,
						gone( productChange( form ) ),
						new Map()
					),
					__( 'Move to Trash anyway', 'casoware-custom-choices' ),
					() => trash.click()
				);
			} else if ( save ) {
				ask(
					event,
					consequencesOf(
						uses,
						unchanged( productChange( form ) ),
						variationChanges( form )
					),
					__( 'Save anyway', 'casoware-custom-choices' ),
					() => save.click()
				);
			} else if ( remove ) {
				ask(
					event,
					withoutVariations( form, [
						Number( remove.getAttribute( 'rel' ) ),
					] ),
					__( 'Remove anyway', 'casoware-custom-choices' ),
					() => remove.click()
				);
			}
		},
		true
	);

	document.addEventListener(
		'change',
		( event ) => {
			const actions = event.target;

			// WooCommerce has a list of things to do with all variations at once.
			if (
				actions instanceof HTMLSelectElement &&
				actions.id === 'field_to_edit' &&
				actions.value === 'delete_all'
			) {
				ask(
					event,
					withoutVariations( form, usedVariations() ),
					__( 'Remove anyway', 'casoware-custom-choices' ),
					() =>
						actions.dispatchEvent(
							new Event( 'change', { bubbles: true } )
						)
				);
			}
		},
		true
	);
}

const usedVariations = (): number[] =>
	settings.uses.parts
		.flatMap( ( { places } ) => places )
		.flatMap( ( { variationId } ) =>
			variationId === null ? [] : [ variationId ]
		);

/**
 * What happens when variations are deleted. Nothing else in the form is saved with that.
 *
 * @param form
 * @param ids
 */
function withoutVariations(
	form: HTMLFormElement,
	ids: number[]
): Consequence[] {
	const product = productChange( form );
	return consequencesOf(
		{ ...settings.uses, hosts: [] },
		unchanged( product ),
		new Map( ids.map( ( id ) => [ id, gone( product ) ] ) )
	);
}

function warn(
	found: Consequence[],
	hasMore: boolean,
	label: string,
	onAccept: () => void
): void {
	let isAccepted = false;
	const back = button( __( 'Go back', 'casoware-custom-choices' ), () =>
		dialog.close()
	);
	const accept = button(
		label,
		() => {
			isAccepted = true;
			dialog.close();
		},
		'button button-primary'
	);
	const dialog = openDialog(
		__( 'Published choices need this product', 'casoware-custom-choices' ),
		element(
			'ul',
			{ class: 'cwchoice-rows' },
			...found.map( row ),
			hasMore &&
				element(
					'li',
					{},
					__(
						'More definitions use this product than are listed here.',
						'casoware-custom-choices'
					)
				)
		),
		element( 'div', { class: 'cwchoice-dialog__buttons' }, back, accept )
	);
	// Only when the dialog is gone can the page take the focus.
	dialog.addEventListener( 'close', () => {
		if ( isAccepted ) {
			onAccept();
		}
	} );
	back.focus();
}

const row = ( { use, places, reasons }: Consequence ) =>
	element(
		'li',
		{},
		element(
			'div',
			{ class: 'cwchoice-rows__head' },
			use.url
				? element( 'a', { href: use.url, target: '_blank' }, use.title )
				: element( 'strong', {}, use.title ),
			element(
				'span',
				{ class: 'cwchoice-quiet' },
				[
					sprintf(
						/* translators: %s: names of products and categories. */
						__( 'On: %s', 'casoware-custom-choices' ),
						use.hosts.join( ', ' )
					),
					...places,
				].join( ' · ' )
			)
		),
		element(
			'ul',
			{},
			...reasons.map( ( reason ) =>
				element(
					'li',
					{},
					places.length > 0 ? partText( reason ) : hostText()
				)
			)
		)
	);

const hostText = () =>
	__(
		'Without a SKU nobody can buy this product with its choices.',
		'casoware-custom-choices'
	);

function partText( reason: Reason ): string {
	switch ( reason ) {
		case 'gone':
			return __(
				'It will be gone, so nobody can choose it any more.',
				'casoware-custom-choices'
			);
		case 'status':
			return __(
				'It will not be published any more, so nobody can choose it.',
				'casoware-custom-choices'
			);
		case 'type':
			return __(
				'With another product type the choice may not find it any more.',
				'casoware-custom-choices'
			);
		case 'mode':
			return __(
				'It will not be approved as a part any more, so nobody can choose it.',
				'casoware-custom-choices'
			);
		case 'alone':
			return __(
				'It is offered as an item of its own, and will not be sold on its own any more.',
				'casoware-custom-choices'
			);
		case 'price':
			return __(
				'Without a price nobody can choose it.',
				'casoware-custom-choices'
			);
		case 'sku':
			return __(
				'Without a SKU nobody can choose it.',
				'casoware-custom-choices'
			);
		case 'stock':
			return __(
				'Its stock will be counted in another way. Check the quantity.',
				'casoware-custom-choices'
			);
	}
}
