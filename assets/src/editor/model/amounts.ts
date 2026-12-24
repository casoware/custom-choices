import {
	readNumber,
	type NumberFormat,
} from '../../configurator/fields/numbers';

/** How the shop writes prices. */
export interface MoneyFormat extends NumberFormat {
	/** Decimals of the currency. */
	decimals: number;
	symbol: string;
	/** As in the settings of WooCommerce. */
	position: string;
}

const BPS_DECIMALS = 2;

/**
 * A number without a sign, times 10 to the power of the scale. Null when it is no such number, has more decimals or
 * is too large. Never a float on the way.
 *
 * @param text   As it was entered.
 * @param scale  Decimals that are allowed.
 * @param format Of the shop.
 */
export function parseScaled(
	text: string,
	scale: number,
	format: NumberFormat
): number | null {
	const parts = /^([0-9]+)(?:\.([0-9]+))?$/.exec(
		readNumber( text, format )
	);
	const fraction = ( parts?.[ 2 ] ?? '' ).replace( /0+$/, '' );

	if ( ! parts || fraction.length > scale ) {
		return null;
	}

	const digits = BigInt( parts[ 1 ] + fraction.padEnd( scale, '0' ) );
	return digits > BigInt( Number.MAX_SAFE_INTEGER ) ? null : Number( digits );
}

/**
 * The opposite, without anything between thousands.
 *
 * @param value   A whole number.
 * @param scale   Its decimals.
 * @param decimal Separator.
 * @param trimmed Without zeros at the end.
 */
export function printScaled(
	value: number,
	scale: number,
	decimal: string,
	trimmed = false
): string {
	const digits = String( Math.abs( value ) ).padStart( scale + 1, '0' );
	const whole = digits.slice( 0, digits.length - scale );
	const fraction = digits.slice( digits.length - scale );
	const shown = trimmed ? fraction.replace( /0+$/, '' ) : fraction;

	return `${ value < 0 ? '-' : '' }${ whole }${
		shown === '' ? '' : decimal + shown
	}`;
}

export const parseAmount = ( text: string, format: MoneyFormat ) =>
	parseScaled( text, format.decimals, format );

export const printAmount = ( minor: number, format: MoneyFormat ) =>
	printScaled( minor, format.decimals, format.decimal );

/**
 * Basis points from a percentage.
 *
 * @param text   Such as `12,5`.
 * @param format Of the shop.
 */
export const parsePercent = ( text: string, format: NumberFormat ) =>
	parseScaled( text, BPS_DECIMALS, format );

export const printPercent = ( bps: number, format: NumberFormat ) =>
	printScaled( bps, BPS_DECIMALS, format.decimal, true );

/**
 * An amount with its currency, for reading.
 *
 * @param minor  In the smallest unit.
 * @param format Of the shop.
 */
export function money( minor: number, format: MoneyFormat ): string {
	const [ whole = '', fraction ] = printScaled(
		Math.abs( minor ),
		format.decimals,
		'.'
	).split( '.' );
	const number =
		whole.replace( /\B(?=(?:[0-9]{3})+$)/g, format.group ) +
		( fraction === undefined ? '' : format.decimal + fraction );
	const space = format.position.endsWith( '_space' ) ? '\u00a0' : '';
	const text = format.position.startsWith( 'right' )
		? number + space + format.symbol
		: format.symbol + space + number;

	return minor < 0 ? `-${ text }` : text;
}

/**
 * A price that WooCommerce stores, rounded half up to the currency as the shop does. Empty without a price.
 *
 * @param stored With a decimal point, such as `9.00`.
 * @param format Of the shop.
 */
export function storedPrice( stored: string, format: MoneyFormat ): string {
	const parts = /^([0-9]+)(?:\.([0-9]*))?$/.exec( stored.trim() );

	if ( ! parts ) {
		return '';
	}

	const fraction = ( parts[ 2 ] ?? '' ).padEnd( format.decimals + 1, '0' );
	const minor =
		BigInt( parts[ 1 ] + fraction.slice( 0, format.decimals ) ) +
		BigInt( fraction.charAt( format.decimals ) >= '5' ? 1 : 0 );

	return money( Number( minor ), format );
}

/**
 * The canonical text of a decimal that may be negative, null when it is none.
 *
 * @param text   As it was entered.
 * @param format Of the shop.
 */
export function parseDecimal(
	text: string,
	format: NumberFormat
): string | null {
	const parts = /^(-?)([0-9]+)(?:\.([0-9]+))?$/.exec(
		readNumber( text, format )
	);

	if ( ! parts ) {
		return null;
	}

	const whole = ( parts[ 2 ] ?? '' ).replace( /^0+(?=[0-9])/, '' );
	const fraction = ( parts[ 3 ] ?? '' ).replace( /0+$/, '' );
	const number = fraction === '' ? whole : `${ whole }.${ fraction }`;

	return number === '0' ? number : `${ parts[ 1 ] }${ number }`;
}

export const printDecimal = ( stored: string, format: NumberFormat ) =>
	/^-?[0-9]+\.[0-9]+$/.test( stored )
		? stored.replace( '.', format.decimal )
		: stored;
