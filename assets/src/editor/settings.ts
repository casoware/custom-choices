import type { MoneyFormat } from './model/amounts';
import type { Template } from './model/templates';

/** What PHP prints for this screen. */
interface Settings {
	restUrl: string;
	nonce: string;
	adminUrl: string;
	pageUrl: string;
	/** The screen that imports old dropdowns. */
	importUrl: string;
	settingsUrl: string;
	/** Empty for who may not open the pick lists. */
	pickListUrl: string;
	decimals: number;
	currency: {
		symbol: string;
		position: string;
		decimalSeparator: string;
		thousandSeparator: string;
	};
	roles: { slug: string; name: string }[];
	locales: string[];
	canUpload: boolean;
	templates: Template[];
	/** Whether the user may create and publish products. */
	canCreate: boolean;
	canPublish: boolean;
	/** Empty when the shop has no taxes. */
	taxClasses: { slug: string; name: string }[];
	shippingClasses: { id: number; name: string }[];
}

interface MediaFrame {
	on: ( event: 'select', callback: () => void ) => void;
	open: () => void;
	state: () => {
		get: ( name: 'selection' ) => {
			first: () => { toJSON: () => { id: number } } | undefined;
		};
	};
}

declare global {
	interface Window {
		cwchoiceEditor: Settings;
		wp?: {
			media?: ( options: {
				title: string;
				multiple: boolean;
				library: { type: string };
				button: { text: string };
			} ) => MediaFrame;
		};
	}
}

export const settings: Settings = window.cwchoiceEditor;

export const moneyFormat: MoneyFormat = {
	decimals: settings.decimals,
	symbol: settings.currency.symbol,
	position: settings.currency.position,
	decimal: settings.currency.decimalSeparator,
	group: settings.currency.thousandSeparator,
};

export const shippingClassName = ( id: number ): string =>
	settings.shippingClasses.find( ( one ) => one.id === id )?.name ??
	`#${ id }`;

/**
 * The address of a definition on this screen, or of the library.
 *
 * @param query Such as `definition`.
 */
export function pageUrl( query: Record< string, string > = {} ): string {
	const url = new URL( settings.pageUrl, window.location.href );

	for ( const [ name, value ] of Object.entries( query ) ) {
		url.searchParams.set( name, value );
	}

	return url.href;
}

export const productUrl = ( id: number ) =>
	new URL(
		`post.php?post=${ id }&action=edit`,
		new URL( settings.adminUrl, window.location.href )
	).href;
