import { __, _x, sprintf } from '@wordpress/i18n';
import {
	basisLabels,
	charsetLabels,
	fulfillmentLabels,
	linkLabels,
	outcomeLabels,
	packageLabels,
	perLabels,
	placementLabels,
	presetLabels,
	priceLabels,
	targetLabels,
	productTypeLabels,
	productPriceLabel,
	shownAsLabels,
	typeLabels,
	weightLabels,
} from '../labels';
import { money, type MoneyFormat, printDecimal, printPercent } from './amounts';
import {
	isObject,
	type Json,
	type JsonObject,
	numberAt,
	printJson,
	textAt,
} from './json';

const printed = ( value: Json | undefined ) =>
	value === undefined ? '' : printJson( value );

/**
 * A price rule in words.
 *
 * @param price  Of the document.
 * @param format Of the shop.
 */
export function priceText( price: JsonObject, format: MoneyFormat ): string {
	const mode = textAt( price, 'mode' );
	const label = ( priceLabels() as Record< string, string > )[ mode ];

	if ( label === undefined ) {
		return printJson( price );
	}

	const amount = numberAt( price, 'amount' );
	const bps = numberAt( price, 'bps' );

	const number = [
		amount === undefined ? '' : money( amount, format ),
		bps === undefined ? '' : `${ printPercent( bps, format ) } %`,
	]
		.filter( Boolean )
		.join( ' ' );

	return [
		number ? `${ label }: ${ number }` : label,
		price.basis === undefined
			? ''
			: ( basisLabels()[ textAt( price, 'basis' ) ] ??
				printed( price.basis ) ),
		price.saleCap === true
			? __( 'never above the current price', 'casoware-custom-choices' )
			: '',
	]
		.filter( Boolean )
		.join( ', ' );
}

export function unitsText( units: JsonObject ): string {
	const per = perLabels()[ textAt( units, 'per' ) ] ?? printed( units.per );
	const count =
		units.count === undefined
			? sprintf(
					/* translators: 1: smallest number, 2: largest, 3: step, 4: number at the start. */
					__(
						'%1$s to %2$s in steps of %3$s, at first %4$s',
						'casoware-custom-choices'
					),
					printed( units.min ),
					printed( units.max ),
					printed( units.step ),
					printed( units.default )
				)
			: printed( units.count );

	return sprintf(
		/* translators: 1: number of units, 2: what it counts for, such as "for each main product". */
		_x( '%1$s %2$s', 'number of units', 'casoware-custom-choices' ),
		count,
		per
	);
}

export function rangeText( range: JsonObject ): string {
	return sprintf(
		/* translators: 1: smallest number, 2: largest. */
		__( '%1$s to %2$s', 'casoware-custom-choices' ),
		printed( range.min ),
		printed( range.max )
	);
}

export const yesNo = ( value: boolean ) =>
	value
		? __( 'yes', 'casoware-custom-choices' )
		: __( 'no', 'casoware-custom-choices' );

/** Names of what targets mean, by kind and ID. */
export type TargetNames = ( kind: string, id: number ) => string;

/**
 * A target in words.
 *
 * @param target Of the document.
 * @param name   Finds products and terms.
 */
export function targetText( target: JsonObject, name: TargetNames ): string {
	const labels = targetLabels();

	return Object.entries( target )
		.map( ( [ kind, value ] ) => {
			if ( kind === 'all' && value === true ) {
				return labels.all;
			}

			if ( kind === 'productType' && typeof value === 'string' ) {
				return productTypeLabels()[ value ] ?? value;
			}

			return labels[ kind ] && typeof value === 'number'
				? `${ labels[ kind ] }: ${ name( kind, value ) }`
				: `${ kind }: ${ printed( value ) }`;
		} )
		.join( ' + ' );
}

/** Labels of properties that are not explained by the one above them. */
export const propertyLabels = (): Record< string, string > => ( {
	label: __( 'Label', 'casoware-custom-choices' ),
	help: __( 'Help text', 'casoware-custom-choices' ),
	placeholder: __( 'Example in the empty field', 'casoware-custom-choices' ),
	content: __( 'Text', 'casoware-custom-choices' ),
	type: __( 'Type', 'casoware-custom-choices' ),
	required: __( 'Required', 'casoware-custom-choices' ),
	visible: __( 'Shown', 'casoware-custom-choices' ),
	privacy: __( 'Private answer', 'casoware-custom-choices' ),
	shownAs: __( 'Show in the cart', 'casoware-custom-choices' ),
	relativeTo: __( 'Show amounts relative to', 'casoware-custom-choices' ),
	default: __( 'Selected at first', 'casoware-custom-choices' ),
	imageId: __( 'Picture', 'casoware-custom-choices' ),
	color: __( 'Color', 'casoware-custom-choices' ),
	code: __( 'Internal code', 'casoware-custom-choices' ),
	instruction: __( 'Note for production', 'casoware-custom-choices' ),
	outcome: __( 'Effect', 'casoware-custom-choices' ),
	minGraphemes: __( 'Fewest characters', 'casoware-custom-choices' ),
	maxGraphemes: __( 'Most characters', 'casoware-custom-choices' ),
	charset: __( 'Characters', 'casoware-custom-choices' ),
	min: __( 'Smallest value', 'casoware-custom-choices' ),
	max: __( 'Largest value', 'casoware-custom-choices' ),
	step: __( 'Step', 'casoware-custom-choices' ),
	scale: __( 'Decimal places', 'casoware-custom-choices' ),
	minSelected: __( 'Fewest options', 'casoware-custom-choices' ),
	maxSelected: __( 'Most options', 'casoware-custom-choices' ),
	select: __( 'Number of products', 'casoware-custom-choices' ),
	units: __( 'Units', 'casoware-custom-choices' ),
	price: __( 'Price', 'casoware-custom-choices' ),
	hostIncentive: __(
		'Discount on the main product',
		'casoware-custom-choices'
	),
	link: __( 'In the cart', 'casoware-custom-choices' ),
	fulfillment: __( 'Supply', 'casoware-custom-choices' ),
	attributes: __( 'Attributes', 'casoware-custom-choices' ),
	productId: __( 'Product', 'casoware-custom-choices' ),
	variationId: __( 'Variation', 'casoware-custom-choices' ),
	reason: __( 'Reason', 'casoware-custom-choices' ),
	preset: __( 'Kind', 'casoware-custom-choices' ),
	priority: __( 'Priority', 'casoware-custom-choices' ),
	placement: __( 'Placement', 'casoware-custom-choices' ),
	replaces: __( 'Replaces', 'casoware-custom-choices' ),
	example: __( 'Saved example', 'casoware-custom-choices' ),
	mode: __( 'Package', 'casoware-custom-choices' ),
	weight: __( 'Weight', 'casoware-custom-choices' ),
	tareGrams: __( 'Packaging in grams', 'casoware-custom-choices' ),
	fixedGrams: __( 'Weight in grams', 'casoware-custom-choices' ),
	lengthMm: __( 'Length in millimeters', 'casoware-custom-choices' ),
	widthMm: __( 'Width in millimeters', 'casoware-custom-choices' ),
	heightMm: __( 'Height in millimeters', 'casoware-custom-choices' ),
	shippingClass: __( 'Shipping class', 'casoware-custom-choices' ),
} );

/**
 * One value of a node, option or binding in words. What is not known is shown as JSON.
 *
 * @param key    Of the property.
 * @param value  Undefined when it is not there.
 * @param format Of the shop.
 */
export function valueText(
	key: string,
	value: Json | undefined,
	format: MoneyFormat
): string {
	if ( value === undefined ) {
		return (
			{
				visible: yesNo( true ),
				shownAs: shownAsLabels().choice,
				relativeTo: productPriceLabel(),
			}[ key ] ?? ''
		);
	}

	if ( typeof value === 'boolean' ) {
		return yesNo( value );
	}

	if ( isObject( value ) ) {
		switch ( key ) {
			case 'price':
				return priceText( value, format );
			case 'units':
				return unitsText( value );
			case 'select':
				return rangeText( value );
			case 'hostIncentive':
				return incentiveText( value, format );
			case 'attributes':
				return Object.entries( value )
					.map(
						( [ axis, chosen ] ) =>
							`${ axis.replace( /^pa_/, '' ) }: ${
								typeof chosen === 'string'
									? chosen
									: __(
											'the shopper chooses',
											'casoware-custom-choices'
										)
							}`
					)
					.join( ', ' );
			default:
				return printJson( value );
		}
	}

	if ( typeof value !== 'string' ) {
		return printJson( value );
	}

	const words: Record< string, Record< string, string > > = {
		fulfillment: fulfillmentLabels(),
		link: linkLabels(),
		outcome: outcomeLabels(),
		charset: charsetLabels(),
		type: typeLabels(),
		preset: presetLabels(),
		placement: placementLabels(),
		mode: packageLabels(),
		weight: weightLabels(),
		shownAs: shownAsLabels(),
		privacy: { public: yesNo( false ), private: yesNo( true ) },
	};

	return (
		words[ key ]?.[ value ] ??
		( [ 'min', 'max', 'step' ].includes( key )
			? printDecimal( value, format )
			: value )
	);
}

export function incentiveText(
	incentive: JsonObject,
	format: MoneyFormat
): string {
	const bps = numberAt( incentive, 'percentOffBps' );
	const amount = numberAt( incentive, 'amountOff' );

	return [
		bps === undefined ? '' : `${ printPercent( bps, format ) } %`,
		amount === undefined ? '' : money( amount, format ),
	]
		.filter( Boolean )
		.join( ' ' );
}
