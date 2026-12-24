import { settings } from '../settings';

/** The language of the shop, as the browser names it. */
const localeOf = () =>
	(
		( document.documentElement.lang || settings.locales[ 0 ] ) ??
		'en'
	).replace( '_', '-' );

/**
 * A moment in the words of the shop's language and the time zone of the browser.
 *
 * @param iso In UTC.
 */
export function dateText( iso: string ): string {
	const date = new Date( iso );

	if ( Number.isNaN( date.getTime() ) ) {
		return iso;
	}

	return new Intl.DateTimeFormat( localeOf(), {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( date );
}

/**
 * A count, with the marks between thousands of the shop's language.
 *
 * @param count
 */
export const numberText = ( count: number ): string =>
	new Intl.NumberFormat( localeOf() ).format( count );
