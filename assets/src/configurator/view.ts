import { openAsks } from './fields/asks';
import { countAt, countBoxes } from './kit/box';
import type { Issue, Line, Quote, Texts } from './server';

/** Announcements closer together than this are joined, so that a screen reader is not interrupted all the time. */
const QUIET_MS = 1000;

/** The form can have answers that it has to leave out, although no control looks different. */
const LEAVE_OUT = new Set( [ 'inactive_answer', 'incompatible_choice' ] );

/** The stock of the main product is not a matter of any choice. */
const STOCK = new Set( [ 'out_of_stock', 'insufficient_stock' ] );

/** Path of the main product. */
const HOST = 'host';

/** Where WooCommerce writes the stock of the chosen variation: in its template, and in its block. */
const NATIVE_STOCK =
	'.single_variation .stock, .wc-block-components-product-stock-indicator';

/** What the script writes into the markup of one configurator. */
export class View {
	private readonly stock: HTMLElement;
	private readonly messages: HTMLElement;
	private readonly summary: HTMLElement;
	private readonly status: HTMLElement;
	private readonly live: HTMLElement;
	private readonly fields: HTMLElement;
	private readonly removed: HTMLElement;
	private hasNewRemoved = false;

	/** What the page says as long as no variation is chosen, when all of them are out of stock. */
	private readonly soldOut: string;

	/** Where the shopper is. */
	private place: Node | null = null;

	/** Path of the control by path of a product that one of its answers adds. */
	private owners = new Map< string, string >();
	private timer = 0;
	private announced = '';
	private owed: string[] = [];
	private signature = '';

	/**
	 * @param root  Element of the configurator.
	 * @param texts In the language of the page.
	 */
	constructor(
		readonly root: HTMLElement,
		private readonly texts: Texts
	) {
		this.stock = this.part( 'stock' );
		this.soldOut = this.stock.textContent.trim();
		this.messages = this.part( 'messages' );
		this.summary = this.part( 'summary' );
		this.status = this.part( 'status' );
		this.live = this.part( 'live' );
		this.fields = this.part( 'fields' );
		this.removed = this.part( 'removed' );
		this.noteShown();
	}

	/** Tell the server which questions the shopper has seen. Only others get their defaults in newer markup. */
	private noteShown(): void {
		let field = this.root.querySelector< HTMLInputElement >( SHOWN );

		if ( ! field ) {
			field = document.createElement( 'input' );
			field.type = 'hidden';
			field.name = 'cwchoice_shown';
			this.part( 'hidden' ).append( field );
		}

		field.value = [
			...this.fields.querySelectorAll< HTMLElement >(
				'[data-cwchoice-control]'
			),
		]
			.map( pathOf )
			.join( ' ' );
	}

	/**
	 * @param target What the shopper used last.
	 */
	follow( target: EventTarget | null ): void {
		this.place = target instanceof Node ? target : null;
	}

	/**
	 * Whether a control has to come from the server again: something about it, or whether it is there, has changed.
	 *
	 * @param quote New answer.
	 */
	isOutdated( quote: Quote ): boolean {
		this.owners = ownersOf( quote );

		// Asked for this state already. A control without a template stays missing, however often one asks.
		if ( ! quote.controls || signatureOf( quote ) === this.signature ) {
			return false;
		}

		const states = statesOf( quote );
		const shown = this.controls( this.fields );

		const isOutdated =
			quote.revision !== this.revision()?.value ||
			quote.issues.some( ( { error } ) => LEAVE_OUT.has( error ) ) ||
			shown.length !== states.size ||
			shown.some(
				( control ) =>
					states.get( pathOf( control ) ) !==
					control.dataset.cwchoiceState
			);

		// Newer markup can have defaults, and then more questions than the state that it was asked for. When that state is
		// back, it is another change.
		if ( ! isOutdated ) {
			this.signature = '';
		}

		return isOutdated;
	}

	/**
	 * Take over the controls that are not the same in newer markup of the form. The others stay as they are, with
	 * whatever is being typed.
	 *
	 * @param html   Of the whole configurator.
	 * @param quote  That made it necessary. Null when there was no price, because the form had no options.
	 * @param isEdit Whether the form is about a build in the cart. That one cannot become a product without options, and
	 *               the shop says so when the form keeps the revision.
	 */
	replaceControls(
		html: string,
		quote: Quote | null,
		isEdit: boolean
	): void {
		this.signature = quote ? signatureOf( quote ) : '';
		const page = new DOMParser().parseFromString( html, 'text/html' );
		const fields = page.querySelector< HTMLElement >(
			'[data-cwchoice-fields]'
		);

		if ( ! fields ) {
			return;
		}

		const removed = page.querySelector< HTMLElement >( REMOVED );
		const emptied = new Set(
			removed?.dataset.cwchoiceRemoved?.split( ' ' ).filter( Boolean )
		);
		const current = new Map(
			this.controls( this.fields ).map( ( control ) => [
				pathOf( control ),
				control,
			] )
		);
		const wanted = this.controls( fields ).map( ( control ) => {
			const old = current.get( pathOf( control ) );

			return old &&
				old.dataset.cwchoiceState === control.dataset.cwchoiceState &&
				! emptied.has( pathOf( control ) )
				? old
				: document.adoptNode( control );
		} );

		const active = this.root.ownerDocument.activeElement;
		const id = active && this.fields.contains( active ) ? active.id : '';
		const cursor = isText( active ) ? active.selectionStart : null;
		const used = [ ...current.values() ].find( ( control ) =>
			control.contains( this.place )
		);
		// The text about removed choices can be among the controls.
		this.fields.before( this.removed );
		this.exchange( [ ...current.values() ], wanted );
		this.noteShown();

		if ( this.hasNewRemoved || removed?.childElementCount ) {
			this.addRemoved( removed, used ? pathOf( used ) : '' );
		}

		const old = this.revision();
		const revision = page.querySelector< HTMLInputElement >( REVISION );

		if ( old && revision ) {
			old.value = revision.value;
		} else if ( revision ) {
			this.part( 'hidden' ).append( document.adoptNode( revision ) );
		} else if ( ! isEdit ) {
			old?.remove();
		}

		if ( id !== '' && this.root.ownerDocument.activeElement !== active ) {
			const next = document.getElementById( id );
			next?.focus( { preventScroll: true } );

			if ( isText( next ) ) {
				next.setSelectionRange( cursor, cursor );
			}
		}
	}

	/**
	 * Controls that stay are not touched. Taken out for only a moment, they would lose the focus, and the page would
	 * become short and jump.
	 *
	 * @param shown  The controls on the page.
	 * @param wanted Those that take their place, in order.
	 */
	private exchange( shown: HTMLElement[], wanted: HTMLElement[] ): void {
		const added = new Map(
			wanted.map( ( control ) => [ pathOf( control ), control ] )
		);

		for ( const old of shown ) {
			const control = added.get( pathOf( old ) );

			if ( ! control ) {
				old.remove();
			} else if ( control !== old ) {
				old.replaceWith( control );
			}
		}

		let next = this.fields.firstElementChild;

		for ( const control of wanted ) {
			if ( control === next ) {
				next = next.nextElementSibling;
			} else {
				this.fields.insertBefore( control, next );
			}
		}
	}

	/**
	 * Say it beside what the shopper just changed, not somewhere below the screen.
	 *
	 * @param removed From the server.
	 * @param path    Of the control that changed; empty when it is not one of the choices, such as the variation.
	 */
	private addRemoved( removed: HTMLElement | null, path: string ): void {
		if ( ! this.hasNewRemoved ) {
			this.removed.replaceChildren();
		}

		this.removed.append( ...( removed?.children ?? [] ) );
		this.hasNewRemoved = true;

		const control = this.controls( this.fields ).find(
			( { dataset } ) => dataset.cwchoiceControl === path
		);
		const isBelow =
			this.place !== null &&
			this.fields.compareDocumentPosition( this.place ) ===
				Node.DOCUMENT_POSITION_FOLLOWING;

		if ( control ) {
			control.after( this.removed );
		} else if ( isBelow ) {
			this.fields.after( this.removed );
		}
	}

	/**
	 * Once the choices have their price: what the form had to leave out stays on the page until the next change.
	 *
	 * @return The same as text, empty when nothing was left out since the last time.
	 */
	settleRemoved(): string {
		if ( ! this.hasNewRemoved ) {
			this.removed.replaceChildren();
			return '';
		}

		this.hasNewRemoved = false;
		// No further than necessary, and not at all when it can be seen.
		this.removed.scrollIntoView( { block: 'nearest' } );
		return [ ...this.removed.querySelectorAll( 'p, li' ) ]
			.map( ( { textContent } ) => textContent.trim() )
			.join( ' ' );
	}

	/** Open the attributes of the products that are chosen now, close the others, and count what is in a box. */
	openAsks(): void {
		openAsks( this.fields );
		countBoxes( this.fields );
	}

	/** Items in the box that the shopper is filling, as text; empty for any other choice. */
	boxCount(): string {
		return countAt( this.place );
	}

	/**
	 * The total, and what nothing else on the page says: that it is for several units, and the notes of the lines.
	 *
	 * @param quote Null while there is no price.
	 */
	showSummary( quote: Quote | null ): void {
		const summary = quote?.valid ? quote.summary : null;
		this.summary.hidden = ! summary;

		if ( ! summary ) {
			return;
		}

		const host = summary.lines.find( ( { path } ) => path === HOST );
		const units = host?.units ?? 1;
		this.part( 'title' ).textContent =
			units > 1
				? this.texts.forMany.replace( '%s', () => String( units ) )
				: this.texts.forOne;
		this.part( 'total' ).textContent = summary.total;
		this.part( 'suffix' ).textContent = summary.suffix;
		this.part( 'notes' ).replaceChildren(
			...summary.lines
				.flatMap( notesOf )
				.map( ( note ) => element( 'p', '', note ) )
		);
	}

	/**
	 * Say that nothing can be bought, before the shopper chooses a variation. After that, WooCommerce says it.
	 *
	 * @param hasVariation Whether one is chosen.
	 * @return Whether it is so.
	 */
	showSoldOut( hasVariation: boolean ): boolean {
		return this.tellStock( hasVariation ? '' : this.soldOut );
	}

	/**
	 * At once after a change. What else is wrong with the stock stays until the new price.
	 *
	 * @param hasVariation Whether one is chosen.
	 */
	followVariation( hasVariation: boolean ): void {
		if (
			this.soldOut !== '' &&
			( ! hasVariation || this.stock.textContent === this.soldOut )
		) {
			this.showSoldOut( hasVariation );
		}
	}

	private tellStock( text: string ): boolean {
		this.stock.textContent = text;
		this.stock.hidden = text === '';
		return text !== '';
	}

	/** Whether WooCommerce says beside the variation that it is out of stock. */
	isSaidByShop(): boolean {
		return [
			...( this.root
				.closest( 'form' )
				?.querySelectorAll< HTMLElement >( NATIVE_STOCK ) ?? [] ),
		].some(
			( place ) =>
				place.getClientRects().length > 0 &&
				( place.classList.contains( 'out-of-stock' ) ||
					place.textContent.trim() === this.texts.soldOut )
		);
	}

	/**
	 * Say above the form and at each control what is wrong.
	 *
	 * @param issues Empty to take everything back.
	 * @param listed Whether to list them above the form too.
	 * @return Those that have a place of their own.
	 */
	showIssues( issues: Issue[], listed: boolean ): Set< Issue > {
		const placed = new Set< Issue >();

		for ( const place of this.fields.querySelectorAll< HTMLElement >(
			'[data-cwchoice-error]'
		) ) {
			place.hidden = true;
			place.textContent = '';
		}

		for ( const input of this.fields.querySelectorAll(
			'[aria-invalid]'
		) ) {
			input.removeAttribute( 'aria-invalid' );
		}

		this.messages.replaceChildren();
		const list = element( 'ul' );
		const seen = new Set< string >();

		for ( const issue of issues ) {
			const control = this.controlOf( issue.place ?? issue.path );
			const place = control?.querySelector< HTMLElement >(
				':scope > [data-cwchoice-error]'
			);
			const inputs = control ? inputsOf( control ) : [];

			if ( place && place.hidden ) {
				place.textContent = issue.message;
				place.hidden = false;
				inputs.forEach( ( input ) =>
					input.setAttribute( 'aria-invalid', 'true' )
				);
				placed.add( issue );
			} else if (
				isAboutHost( issue ) &&
				! listed &&
				this.stock.isConnected
			) {
				this.tellStock( issue.message );
				placed.add( issue );
			}

			if ( ! seen.has( issue.message ) ) {
				seen.add( issue.message );
				const item = element( 'li' );
				const target = control?.id || inputs[ 0 ]?.id;

				if ( target ) {
					const link = element( 'a', '', issue.message );
					link.setAttribute( 'href', `#${ target }` );
					item.append( link );
				} else {
					item.textContent = issue.message;
				}

				list.append( item );
			}
		}

		if ( listed && issues.length > 0 ) {
			const box = element( 'div', 'cwchoice-errors' );
			box.append(
				element( 'p', 'cwchoice-errors__title', this.texts.check ),
				list
			);
			this.messages.append( box );
		}

		return placed;
	}

	/** How the choices differ from an earlier order says nothing any more once they are in the cart. */
	dropChanges(): void {
		this.part( 'changes' ).remove();
	}

	focusMessages(): void {
		this.messages.focus();
	}

	/**
	 * A line below the price.
	 *
	 * @param text    Empty for nothing.
	 * @param actions What the shopper can do about it.
	 */
	showStatus( text: string, ...actions: HTMLElement[] ): void {
		this.status.replaceChildren(
			...( text === '' ? [] : [ element( 'span', '', text ) ] ),
			...actions.flatMap( ( action ) => [ ' ', action ] )
		);
	}

	/**
	 * For screen readers, once the last change has settled.
	 *
	 * @param text  What to say. The same text is not repeated.
	 * @param first What to say before it. It is said even if the shopper goes on at once and the text is out of date.
	 */
	announce( text: string, first = '' ): void {
		this.owed.push( first );
		window.clearTimeout( this.timer );
		this.timer = window.setTimeout( () => {
			const all = [ ...this.owed, text ].filter( Boolean ).join( ' ' );
			this.owed = [];

			if ( all !== this.announced ) {
				this.announced = all;
				this.live.textContent = all;
			}
		}, QUIET_MS );
	}

	/**
	 * The price as a sentence.
	 *
	 * @param quote Current offer.
	 */
	totalOf( quote: Quote ): string {
		const total = quote.summary?.total;
		return total ? this.texts.total.replace( '%s', () => total ) : '';
	}

	/**
	 * @param isBusy Whether the price on the page may be out of date.
	 */
	setBusy( isBusy: boolean ): void {
		this.summary.setAttribute( 'aria-busy', String( isBusy ) );
	}

	private controls( fields: ParentNode ): HTMLElement[] {
		return [
			...fields.querySelectorAll< HTMLElement >(
				':scope > [data-cwchoice-control]'
			),
		];
	}

	/**
	 * The control that an issue is about: its own path, the path of a product that an answer adds, or something below.
	 *
	 * @param path Of the issue.
	 */
	private controlOf( path: string ): HTMLElement | null {
		const at = ( place: string ) =>
			this.fields.querySelector< HTMLElement >(
				`[data-cwchoice-control="${ CSS.escape( place ) }"]`
			);
		const control = at( path ) ?? at( this.owners.get( path ) ?? '' );

		return (
			control ??
			( path.includes( '/' )
				? this.controlOf( path.slice( 0, path.lastIndexOf( '/' ) ) )
				: null )
		);
	}

	/**
	 * Whether there is anything to choose. Options can belong to only some variations; until one of these is chosen, the
	 * product is sold like any other.
	 */
	get hasOptions(): boolean {
		return this.revision() !== null;
	}

	private revision(): HTMLInputElement | null {
		return this.root.querySelector( REVISION );
	}

	private part( name: string ): HTMLElement {
		return (
			this.root.querySelector< HTMLElement >(
				`[data-cwchoice-${ name }]`
			) ??
			// A template of a theme may leave a part out.
			document.createElement( 'div' )
		);
	}
}

const REVISION = 'input[name="cwchoice[definitionRevision]"]';
const SHOWN = 'input[name="cwchoice_shown"]';
const REMOVED = '[data-cwchoice-removed]';

const isText = (
	field: Element | null
): field is HTMLInputElement | HTMLTextAreaElement =>
	field instanceof HTMLTextAreaElement ||
	( field instanceof HTMLInputElement && field.type === 'text' );

export const isAboutHost = ( { error, path, place = path }: Issue ): boolean =>
	place === HOST && STOCK.has( error );

/**
 * What the shopper has to know about one line, with the name of its product or choice. The page is about the main
 * product anyway.
 *
 * @param line Of the price.
 */
function notesOf( line: Line ): string[] {
	const name =
		line.units !== null || [ '', line.name ].includes( line.label )
			? line.name
			: `${ line.label }: ${ line.name }`;
	return line.path === HOST
		? line.notes
		: line.notes.map( ( note ) => `${ name }: ${ note }` );
}

/**
 * What to mark when the answer is wrong. Radio buttons cannot be wrong, only their group can.
 *
 * @param control
 */
function inputsOf( control: HTMLElement ): Element[] {
	return control.getAttribute( 'role' ) === 'radiogroup'
		? [ control ]
		: [ ...control.querySelectorAll( '[data-cwchoice-input]' ) ].filter(
				( input ) =>
					input.closest( '[data-cwchoice-control]' ) === control
			);
}

/**
 * @param quote          Answer of the server.
 * @param quote.controls
 */
function ownersOf( { controls = [] }: Quote ): Map< string, string > {
	return new Map(
		controls.flatMap( ( { path, products = [], options = [] } ) => {
			const scope = path.slice( 0, path.lastIndexOf( '/' ) + 1 );

			return [
				...products,
				...options.flatMap( ( option ) => option.products ),
			].flatMap( ( { role } ) =>
				role ? [ [ scope + role, path ] as const ] : []
			);
		} )
	);
}

function pathOf( control: HTMLElement ): string {
	return control.dataset.cwchoiceControl ?? '';
}

function signatureOf( quote: Quote ): string {
	return JSON.stringify( [ quote.revision, [ ...statesOf( quote ) ] ] );
}

/**
 * The controls that have markup of their own. Questions about a chosen product are inside their slot.
 *
 * @param quote Answer of the server.
 */
function statesOf( quote: Quote ): Map< string, string > {
	return new Map(
		( quote.controls ?? [] )
			.filter(
				( { path, visible } ) => visible && ! path.includes( '/' )
			)
			.map( ( { path, state } ) => [ path, state ] )
	);
}

function element( tag: string, name = '', text = '' ): HTMLElement {
	const created = document.createElement( tag );
	created.className = name;
	created.textContent = text;
	return created;
}
