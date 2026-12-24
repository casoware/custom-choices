import type { Uses } from './consequences';

/** What PHP prints for the product screen. */
interface Settings {
	productId: number;
	/** The library; its address takes `definition`, `template` and the filters. */
	pageUrl: string;
	/** What the published definitions need of this product. */
	uses: Uses;
}

declare global {
	interface Window {
		cwchoiceProduct: Settings;
	}
}

export const settings: Settings = window.cwchoiceProduct;

/**
 * An address of the library or the editor.
 *
 * @param query
 */
export function pageUrl( query: Record< string, string | number > ): string {
	const url = new URL( settings.pageUrl, window.location.href );

	for ( const [ name, value ] of Object.entries( query ) ) {
		url.searchParams.set( name, String( value ) );
	}

	return url.href;
}
