import { __, sprintf } from '@wordpress/i18n';
import type { EffectName } from './model/rules';
import type { NodeType, PriceMode } from './model/nodes';
import type { Template } from './model/templates';
import type { Status } from './session/api';

/** Words for the values of a document. Functions, because translations are loaded after the script. */

export const typeLabels = (): Record< NodeType, string > => ( {
	text: __( 'Text', 'casoware-custom-choices' ),
	textarea: __( 'Long text', 'casoware-custom-choices' ),
	email: __( 'Email address', 'casoware-custom-choices' ),
	url: __( 'Web address', 'casoware-custom-choices' ),
	number: __( 'Number', 'casoware-custom-choices' ),
	amount: __( 'Amount of money', 'casoware-custom-choices' ),
	select: __( 'Dropdown', 'casoware-custom-choices' ),
	radio: __( 'Radio buttons', 'casoware-custom-choices' ),
	swatch: __( 'Swatches', 'casoware-custom-choices' ),
	checkboxes: __( 'Checkboxes', 'casoware-custom-choices' ),
	multiselect: __( 'Long list of checkboxes', 'casoware-custom-choices' ),
	images: __( 'Images', 'casoware-custom-choices' ),
	toggle: __( 'Yes or no', 'casoware-custom-choices' ),
	slot: __( 'Products', 'casoware-custom-choices' ),
	box: __( 'Box to fill', 'casoware-custom-choices' ),
	section: __( 'Section title', 'casoware-custom-choices' ),
	heading: __( 'Heading', 'casoware-custom-choices' ),
	paragraph: __( 'Paragraph', 'casoware-custom-choices' ),
	image: __( 'Picture', 'casoware-custom-choices' ),
	html: __( 'HTML', 'casoware-custom-choices' ),
	separator: __( 'Line', 'casoware-custom-choices' ),
} );

export const priceLabels = (): Record< PriceMode, string > => ( {
	catalog: __( 'Catalog price', 'casoware-custom-choices' ),
	included: __( 'Included, no charge', 'casoware-custom-choices' ),
	fixed: __( 'Fixed price', 'casoware-custom-choices' ),
	amountOff: __( 'Amount off', 'casoware-custom-choices' ),
	percentOff: __( 'Percent off', 'casoware-custom-choices' ),
	percentPayable: __( 'Percent of its price', 'casoware-custom-choices' ),
	percentOfHost: __(
		'Percent of the main product’s price',
		'casoware-custom-choices'
	),
	answer: __( 'Amount that the shopper enters', 'casoware-custom-choices' ),
} );

export const basisLabels = (): Record< string, string > => ( {
	active: __( 'current price', 'casoware-custom-choices' ),
	regular: __( 'regular price', 'casoware-custom-choices' ),
} );

export const fulfillmentLabels = (): Record< string, string > => ( {
	installed: __( 'Installed in the product', 'casoware-custom-choices' ),
	loose: __( 'Supplied separately', 'casoware-custom-choices' ),
	virtual: __( 'Service, nothing to ship', 'casoware-custom-choices' ),
} );

export const perLabels = (): Record< string, string > => ( {
	host: __( 'for each main product', 'casoware-custom-choices' ),
	group: __( 'once per purchase', 'casoware-custom-choices' ),
	answer: __( 'times the entered number', 'casoware-custom-choices' ),
} );

export const outcomeLabels = (): Record< string, string > => ( {
	base: __( 'Included in base', 'casoware-custom-choices' ),
	bindings: __( 'Adds products', 'casoware-custom-choices' ),
	none: __( 'Nothing', 'casoware-custom-choices' ),
} );

export const linkLabels = (): Record< string, string > => ( {
	linked: __( 'Belongs to the main product', 'casoware-custom-choices' ),
	independent: __(
		'An item of its own, at the catalog price',
		'casoware-custom-choices'
	),
	shopper: __( 'The shopper decides', 'casoware-custom-choices' ),
} );

export const shownAsLabels = (): Record< string, string > => ( {
	choice: __( 'As a choice of the product', 'casoware-custom-choices' ),
	item: __( 'As an item of its own', 'casoware-custom-choices' ),
} );

/** What amounts are relative to when no option is chosen for it. */
export const productPriceLabel = () =>
	__( 'The price of the product', 'casoware-custom-choices' );

export const charsetLabels = (): Record< string, string > => ( {
	any: __( 'Any characters', 'casoware-custom-choices' ),
	letters: __( 'Letters', 'casoware-custom-choices' ),
	digits: __( 'Digits', 'casoware-custom-choices' ),
	alphanumeric: __( 'Letters and digits', 'casoware-custom-choices' ),
} );

/** What a merchant starts with. */
export const templateLabels = (): Record< Template, string > => ( {
	fields: __( 'Add fields', 'casoware-custom-choices' ),
	accessories: __( 'Add accessories', 'casoware-custom-choices' ),
	kit: __( 'Create a kit', 'casoware-custom-choices' ),
	box: __( 'Fill a box', 'casoware-custom-choices' ),
} );

export const presetLabels = (): Record< string, string > => ( {
	fields: __( 'Fields', 'casoware-custom-choices' ),
	accessories: __( 'Accessories', 'casoware-custom-choices' ),
	kit: __( 'Kit', 'casoware-custom-choices' ),
	guided: __( 'Guided build', 'casoware-custom-choices' ),
} );

export const statusLabels = (): Record< Status, string > => ( {
	draft: __( 'Draft', 'casoware-custom-choices' ),
	published: __( 'Published', 'casoware-custom-choices' ),
	paused: __( 'Paused', 'casoware-custom-choices' ),
	trashed: __( 'Trash', 'casoware-custom-choices' ),
} );

export const effectLabels = (): Record< EffectName, string > => ( {
	hide: __( 'Hide', 'casoware-custom-choices' ),
	disable: __( 'Disable', 'casoware-custom-choices' ),
	require: __( 'Require', 'casoware-custom-choices' ),
	allowOnly: __( 'Allow only these products', 'casoware-custom-choices' ),
	exclude: __( 'Exclude these products', 'casoware-custom-choices' ),
	units: __( 'Limit the units', 'casoware-custom-choices' ),
} );

export const operatorLabels = (): Record< string, string > => ( {
	eq: __( 'is', 'casoware-custom-choices' ),
	ne: __( 'is not', 'casoware-custom-choices' ),
	in: __( 'is one of', 'casoware-custom-choices' ),
	contains: __( 'includes', 'casoware-custom-choices' ),
	lt: __( 'is less than', 'casoware-custom-choices' ),
	lte: __( 'is at most', 'casoware-custom-choices' ),
	gt: __( 'is more than', 'casoware-custom-choices' ),
	gte: __( 'is at least', 'casoware-custom-choices' ),
	isSet: __( 'is answered', 'casoware-custom-choices' ),
	isUnset: __( 'is not answered', 'casoware-custom-choices' ),
} );

export const hostLabels = (): Record< string, string > => ( {
	quantity: __( 'Quantity', 'casoware-custom-choices' ),
	productId: __( 'Main product', 'casoware-custom-choices' ),
	variationId: __( 'Variation', 'casoware-custom-choices' ),
} );

export const packageLabels = (): Record< string, string > => ( {
	host: __( 'Like the main product', 'casoware-custom-choices' ),
	assembled: __( 'Assembled in one package', 'casoware-custom-choices' ),
	loose: __( 'Only the parts, loose', 'casoware-custom-choices' ),
	virtual: __( 'Nothing to ship', 'casoware-custom-choices' ),
} );

export const weightLabels = (): Record< string, string > => ( {
	host: __( 'Weight of the main product', 'casoware-custom-choices' ),
	fixed: __( 'A fixed weight', 'casoware-custom-choices' ),
	tare_plus_parts: __(
		'Packaging and installed parts',
		'casoware-custom-choices'
	),
} );

export const placementLabels = (): Record< string, string > => ( {
	form: __( 'In the product form', 'casoware-custom-choices' ),
	manual: __( 'Where the block or shortcode is', 'casoware-custom-choices' ),
} );

export const targetLabels = (): Record< string, string > => ( {
	productId: __( 'Product', 'casoware-custom-choices' ),
	variationId: __( 'Variation', 'casoware-custom-choices' ),
	category: __( 'Category', 'casoware-custom-choices' ),
	tag: __( 'Tag', 'casoware-custom-choices' ),
	productType: __( 'Product type', 'casoware-custom-choices' ),
	all: __( 'Whole shop', 'casoware-custom-choices' ),
} );

export const productTypeLabels = (): Record< string, string > => ( {
	simple: __( 'Simple products', 'casoware-custom-choices' ),
	variable: __( 'Variable products', 'casoware-custom-choices' ),
} );

/**
 * What a button does, with the name of what it does it to, for people who hear only the button.
 *
 * @param action
 * @param name
 */
export const named = ( action: string, name: string ) =>
	/* translators: 1: what a button does, 2: the name of a thing. */
	sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), action, name );

export const unnamed = () => __( '(no label)', 'casoware-custom-choices' );

/**
 * A language in its own words, such as "Deutsch (de_DE)".
 *
 * @param locale As WordPress names it.
 */
export function localeName( locale: string ): string {
	try {
		const tag = locale.split( '_' ).slice( 0, 2 ).join( '-' );
		const name = new Intl.DisplayNames( [ tag ], {
			type: 'language',
		} ).of( tag );
		return name ? `${ name } (${ locale })` : locale;
	} catch {
		return locale;
	}
}
