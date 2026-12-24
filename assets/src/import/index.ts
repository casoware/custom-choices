import './style.scss';

/** What PHP prints for the import screen. */
interface Settings {
	searchUrl: string;
	nonce: string;
}

interface Found {
	id: number;
	name: string;
	sku: string;
}

declare global {
	interface Window {
		cwchoiceImport: Settings;
	}
}

/** Between two keys, before the server is asked. */
const PAUSE = 250;

const MOST = 20;

const { searchUrl, nonce } = window.cwchoiceImport;
const root = document.querySelector( '.cwchoice-import' );
const found = document.getElementById( 'cwchoice-found' );
let timer = 0;
let asked: AbortController | undefined;

/**
 * Show the fields of a product only where the option is one.
 *
 * @param option
 */
function showFields( option: Element ): void {
	const use = option.querySelector< HTMLSelectElement >(
		'[data-cwchoice-use]'
	);

	if ( use ) {
		option
			.querySelectorAll< HTMLElement >( '[data-cwchoice-part]' )
			.forEach( ( field ) => {
				field.hidden = use.value !== 'part';
			} );
	}
}

/**
 * Offer the products that a text can mean. Without an answer the field still takes any SKU or ID.
 *
 * @param list
 * @param text
 */
async function suggest( list: HTMLElement, text: string ): Promise< void > {
	asked?.abort();
	asked = new AbortController();
	const url = new URL( searchUrl );
	url.searchParams.set( 'search', text );
	url.searchParams.set( 'perPage', String( MOST ) );

	try {
		const answer = await fetch( url, {
			headers: { 'X-WP-Nonce': nonce },
			signal: asked.signal,
		} );
		const { items = [] }: { items?: Found[] } = await answer.json();
		list.replaceChildren(
			...items.map( ( { id, name, sku } ) => {
				const entry = document.createElement( 'option' );
				entry.value = `#${ id }`;
				entry.label = [ name, sku, entry.value ]
					.filter( Boolean )
					.join( ' · ' );
				return entry;
			} )
		);
	} catch {
		// The next key asks again.
	}
}

root?.querySelectorAll( '[data-cwchoice-option]' ).forEach( ( option ) => {
	showFields( option );
	option.addEventListener( 'change', () => showFields( option ) );

	// A suggestion is text without the script, and a button with it.
	option
		.querySelectorAll< HTMLElement >( '[data-cwchoice-candidate]' )
		.forEach( ( candidate ) => {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'button-link';
			button.textContent = candidate.textContent;
			button.addEventListener( 'click', () => {
				const field = option.querySelector< HTMLInputElement >(
					'[data-cwchoice-part] input'
				);

				if ( field ) {
					field.value = candidate.dataset.cwchoiceCandidate ?? '';
					field.focus();
				}
			} );
			candidate.replaceChildren( button );
		} );
} );

if ( found ) {
	root?.addEventListener( 'input', ( { target } ) => {
		if (
			target instanceof HTMLInputElement &&
			target.getAttribute( 'list' ) === found.id
		) {
			const text = target.value.trim();
			window.clearTimeout( timer );

			if ( text.length > 1 && ! text.startsWith( '#' ) ) {
				timer = window.setTimeout(
					() => void suggest( found, text ),
					PAUSE
				);
			}
		}
	} );
}
