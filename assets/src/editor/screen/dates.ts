import { settings } from '../settings';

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

	const locale =
		( document.documentElement.lang || settings.locales[ 0 ] ) ?? 'en';
	return new Intl.DateTimeFormat( locale.replace( '_', '-' ), {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( date );
}
