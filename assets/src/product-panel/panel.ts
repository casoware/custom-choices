import { __, sprintf } from '@wordpress/i18n';
import type { ListItem } from '../editor/session/api';
import { badge, chooseDefinition, messageOf } from './choose';
import { button, element } from './dom';
import { pageUrl, settings } from './settings';
import {
	attach,
	copyFor,
	type Place,
	type Reach,
	readUsage,
	type Role,
	type UsageItem,
} from './usage';

const { productId } = settings;

/**
 * Definitions and uses of this product. They are read when somebody opens the tab.
 *
 * @param root
 */
export function drawPanel( root: HTMLElement ): void {
	const choices = section(
		__( 'Choices of this product', 'casoware-custom-choices' ),
		'host',
		reaches
	);
	const uses = section(
		__( 'Where used', 'casoware-custom-choices' ),
		'component',
		places
	);

	choices.root.querySelector( 'h3' )?.after(
		element(
			'div',
			{ class: 'cwchoice-buttons' },
			...Object.entries( {
				fields: __( 'Add fields', 'casoware-custom-choices' ),
				accessories: __(
					'Recommend accessories',
					'casoware-custom-choices'
				),
				kit: __( 'Create a kit', 'casoware-custom-choices' ),
				box: __( 'Fill a box', 'casoware-custom-choices' ),
			} ).map( ( [ template, label ] ) =>
				element(
					'a',
					{
						class: 'button',
						href: pageUrl( { template, product: productId } ),
					},
					label
				)
			),
			button(
				__( 'Attach a definition…', 'casoware-custom-choices' ),
				() =>
					chooseDefinition(
						__( 'Attach a definition', 'casoware-custom-choices' ),
						__( 'Attach', 'casoware-custom-choices' ),
						async ( item ) => {
							const text = await attached( item );
							void choices.load();
							return text;
						}
					)
			),
			button( __( 'Copy a definition…', 'casoware-custom-choices' ), () =>
				chooseDefinition(
					__(
						'Copy a definition for this product',
						'casoware-custom-choices'
					),
					__( 'Copy', 'casoware-custom-choices' ),
					async ( { key, title } ) => {
						const copy = await copyFor(
							key,
							sprintf(
								/* translators: 1: title of a definition, 2: ID of a product. */
								__(
									'%1$s for product %2$d',
									'casoware-custom-choices'
								),
								title || key,
								productId
							),
							productId
						);
						window.location.assign(
							pageUrl( { definition: copy } )
						);
						return null;
					}
				)
			)
		)
	);
	root.append( choices.root, uses.root );

	new IntersectionObserver( ( [ entry ], observer ) => {
		if ( entry?.isIntersecting ) {
			observer.disconnect();
			void choices.load();
			void uses.load();
		}
	} ).observe( root );
}

/**
 * Attach, and what to say about it.
 *
 * @param item
 */
async function attached( item: ListItem ): Promise< string > {
	const name = item.title || item.key;

	switch ( await attach( item.key, productId ) ) {
		case 'included':
			return sprintf(
				/* translators: %s: title of a definition. */
				__(
					'%s names this product already.',
					'casoware-custom-choices'
				),
				name
			);
		case 'excluded':
			return sprintf(
				/* translators: %s: title of a definition. */
				__(
					'%s excludes this product. Open it and remove the exclusion first.',
					'casoware-custom-choices'
				),
				name
			);
		case 'damaged':
			return sprintf(
				/* translators: %s: title of a definition. */
				__(
					'The draft of %s cannot be read. Open it to repair it.',
					'casoware-custom-choices'
				),
				name
			);
		case 'hidden':
			return sprintf(
				/* translators: %s: title of a definition. */
				__(
					'%s now names this product, but another of its exclusions still leaves the product out.',
					'casoware-custom-choices'
				),
				name
			);
		default:
			return sprintf(
				/* translators: %s: title of a definition. */
				__(
					'Added to the draft of %s. The shop shows it when you publish the definition.',
					'casoware-custom-choices'
				),
				name
			);
	}
}

/**
 * A title and a list that grows page by page.
 *
 * @param title
 * @param role
 * @param details Of one definition.
 */
function section(
	title: string,
	role: Role,
	details: ( item: UsageItem ) => Node[]
): { root: HTMLElement; load: () => Promise< void > } {
	const id = `cwchoice-${ role }`;
	const list = element( 'ul', { class: 'cwchoice-rows' } );
	const said = element( 'p', { role: 'status', class: 'cwchoice-said' } );
	const more = button(
		__( 'Show more', 'casoware-custom-choices' ),
		() => void read( page + 1 ),
		'button-link'
	);
	const library = element(
		'a',
		{
			href: pageUrl( {
				[ role === 'host' ? 'product' : 'component' ]: productId,
			} ),
		},
		__( 'Show in the library', 'casoware-custom-choices' )
	);
	let page = 1;

	const read = async ( next: number ) => {
		said.textContent = __( 'Loading…', 'casoware-custom-choices' );

		try {
			const answer = await readUsage( productId, role, next );
			page = next;

			if ( next === 1 ) {
				list.replaceChildren();
			}

			const rows = answer.items.map( ( item ) => row( item, details ) );
			const isPressed = more === more.ownerDocument.activeElement;
			list.append( ...rows );
			more.hidden = next >= answer.pages;

			if ( isPressed && more.hidden ) {
				// The button is gone, so whoever pressed it goes on with what it brought.
				rows[ 0 ]?.querySelector( 'a' )?.focus();
			}

			library.hidden = answer.total === 0;
			said.textContent = answer.total === 0 ? nothing( role ) : '';
		} catch ( error ) {
			said.textContent = messageOf( error );
		}
	};

	more.hidden = true;
	library.hidden = true;

	return {
		root: element(
			'section',
			{ class: 'cwchoice-section', 'aria-labelledby': id },
			element( 'h3', { id }, title ),
			said,
			list,
			element( 'div', { class: 'cwchoice-foot' }, more, library )
		),
		load: () => read( 1 ),
	};
}

const nothing = ( role: Role ) =>
	role === 'host'
		? __(
				'No definition is for this product yet.',
				'casoware-custom-choices'
			)
		: __(
				'No definition offers or adds this product.',
				'casoware-custom-choices'
			);

const row = ( item: UsageItem, details: ( item: UsageItem ) => Node[] ) =>
	element(
		'li',
		{},
		element(
			'div',
			{ class: 'cwchoice-rows__head' },
			element( 'a', { href: item.editUrl }, item.title || item.key ),
			badge( item.status )
		),
		...details( item )
	);

/**
 * How the definition gets to this product.
 *
 * @param item
 * @param item.reachedBy
 */
const reaches = ( { reachedBy }: UsageItem ): Node[] => [
	element(
		'ul',
		{ class: 'cwchoice-quiet' },
		...reachedBy.map( ( reach ) =>
			element( 'li', {}, dotted( [ reachText( reach ), when( reach ) ] ) )
		)
	),
];

const reachText = ( { name, target }: Reach ) =>
	target.productId === productId && Object.keys( target ).length === 1
		? __( 'This product', 'casoware-custom-choices' )
		: name;

/**
 * For which products the definition is, and where in it this product is.
 *
 * @param item
 */
const places = ( item: UsageItem ): Node[] => [
	element(
		'ul',
		{ class: 'cwchoice-quiet' },
		element(
			'li',
			{},
			sprintf(
				/* translators: %s: names of products and categories. */
				__( 'On: %s', 'casoware-custom-choices' ),
				item.targets.join( ', ' ) ||
					__( 'no product yet', 'casoware-custom-choices' )
			)
		),
		...item.places.map( ( place ) =>
			element( 'li', {}, dotted( placeTexts( place ) ) )
		),
		item.hasMorePlaces &&
			element(
				'li',
				{},
				__( 'and more places', 'casoware-custom-choices' )
			)
	),
];

const placeTexts = ( place: Place ) => [
	[ place.label, place.optionLabel ].filter( Boolean ).join( ' › ' ),
	place.variationId === null ? '' : place.name,
	place.priceText,
	place.link === 'linked' ? '' : place.linkText,
	when( place ),
];

const dotted = ( texts: string[] ) => texts.filter( Boolean ).join( ' · ' );

/**
 * What differs between the draft and what is in force.
 *
 * @param since
 * @param since.inDraft
 * @param since.inPublished
 */
function when( { inDraft, inPublished }: Place | Reach ): string {
	if ( inDraft && inPublished ) {
		return '';
	}

	return inDraft
		? __( 'only in the draft', 'casoware-custom-choices' )
		: __( 'only in the published revision', 'casoware-custom-choices' );
}
