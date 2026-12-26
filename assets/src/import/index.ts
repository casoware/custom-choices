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
	price: { text: string } | null;
}

declare global {
	interface Window {
		cwchoiceImport: Settings;
	}
}

/** Between two keys, before the server is asked. */
const PAUSE = 250;

const MOST = 20;

/** Where the name of the tab for a new product is kept while the form is sent. */
const TAB = 'cwchoice-import-tab';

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
			...items.map( ( { id, name, sku, price } ) => {
				const entry = document.createElement( 'option' );
				entry.value = `#${ id }`;
				entry.label = [ name, sku, entry.value ]
					.filter( Boolean )
					.join( ' · ' );
				entry.dataset.price = price?.text;
				return entry;
			} )
		);
	} catch {
		// The next key asks again.
	}
}

/**
 * Beside the price of the option, what the product costs alone. Of one that nobody has suggested it is not known
 * before the decision is saved.
 *
 * @param option
 */
function followProduct( option: Element ): void {
	const field = option.querySelector< HTMLInputElement >( 'input[list]' );
	const own = option.querySelector< HTMLElement >( '[data-cwchoice-own]' );

	if ( ! field || ! own ) {
		return;
	}

	const variations = option.querySelector< HTMLElement >(
		'[data-cwchoice-family]'
	);
	const saved = { product: field.value, text: own.textContent };
	field.addEventListener( 'input', () => {
		const price = Array.from(
			found?.querySelectorAll( 'option' ) ?? []
		).find( ( { value } ) => value === field.value )?.dataset.price;
		const suggested = price
			? own.dataset.cwchoiceOwn?.replace( '%s', () => price )
			: '';
		own.textContent =
			field.value === saved.product ? saved.text : ( suggested ?? '' );

		// They belong to the saved product. Another one shows its own once it is saved.
		if ( variations ) {
			variations.hidden = field.value !== saved.product;
		}
	} );
}

root?.querySelectorAll( '[data-cwchoice-option]' ).forEach( ( option ) => {
	showFields( option );
	followProduct( option );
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
					field.dispatchEvent( new Event( 'input' ) );
					field.focus();
				}
			} );
			candidate.replaceChildren( button );
		} );
} );

/**
 * The ticks of the list. The box for all rows and a range with the shift key are those of every table in the admin,
 * which change the boxes without an event of their own.
 */
const rows = Array.from(
	root?.querySelectorAll< HTMLInputElement >( '[name="chosen[]"]' ) ?? []
);
const ticked = root?.querySelector< HTMLElement >( '[data-cwchoice-ticked]' );

function countTicks(): void {
	if ( ticked ) {
		ticked.textContent = ( ticked.dataset.cwchoiceTicked ?? '' ).replace(
			'%d',
			String( rows.filter( ( { checked } ) => checked ).length )
		);
	}
}

if ( ticked ) {
	countTicks();
	root?.querySelector( '.cwchoice-table' )?.addEventListener( 'click', () =>
		window.setTimeout( countTicks )
	);
}

root?.querySelectorAll< HTMLButtonElement >( '[data-cwchoice-tick]' ).forEach(
	( button ) => {
		button.hidden = false;
		button.addEventListener( 'click', () => {
			rows.forEach( ( row ) => {
				row.checked =
					row.dataset.status === button.dataset.cwchoiceTick;
			} );
			countTicks();
		} );
	}
);

// Browsers let a page open a tab only during a click, and the product does not exist before the form was sent. So the
// click opens an empty tab, and the page that comes back sends it to the product, or closes it when there is none.
root?.querySelectorAll( 'button[name="create"]' ).forEach( ( button ) =>
	button.addEventListener( 'click', () => {
		const name = `cwchoice-${ Date.now() }`;

		if ( window.open( '', name ) ) {
			window.sessionStorage.setItem( TAB, name );
		}
	} )
);

const tab = window.sessionStorage.getItem( TAB );

if ( tab ) {
	window.sessionStorage.removeItem( TAB );
	const created = root?.querySelector< HTMLAnchorElement >(
		'[data-cwchoice-created]'
	);

	if ( created ) {
		window.open( created.href, tab );
	} else {
		window.open( '', tab )?.close();
	}
}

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
