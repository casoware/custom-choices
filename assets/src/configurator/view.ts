import type { Issue, Quote, Texts } from './server';

/** Announcements closer together than this are joined, so that a screen reader is not interrupted all the time. */
const QUIET_MS = 1000;

/** What the script writes into the markup of one configurator. */
export class View {
	private readonly messages: HTMLElement;
	private readonly summary: HTMLElement;
	private readonly status: HTMLElement;
	private readonly live: HTMLElement;
	private readonly fields: HTMLElement;
	private timer = 0;
	private announced = '';
	private signature = '';

	/**
	 * @param root  Element of the configurator.
	 * @param texts In the language of the page.
	 */
	constructor(
		readonly root: HTMLElement,
		private readonly texts: Texts
	) {
		this.messages = this.part( 'messages' );
		this.summary = this.part( 'summary' );
		this.status = this.part( 'status' );
		this.live = this.part( 'live' );
		this.fields = this.part( 'fields' );
	}

	/**
	 * Whether a control has to come from the server again: something about it, or whether it is there, has changed.
	 *
	 * @param quote New answer.
	 */
	isOutdated( quote: Quote ): boolean {
		// Asked for this state already. A control without a template stays missing, however often one asks.
		if ( ! quote.controls || signatureOf( quote ) === this.signature ) {
			return false;
		}

		const states = statesOf( quote );
		const shown = this.controls( this.fields );

		return (
			quote.revision !== this.revision()?.value ||
			shown.length !== states.size ||
			shown.some(
				( control ) =>
					states.get( pathOf( control ) ) !==
					control.dataset.cwchoiceState
			)
		);
	}

	/**
	 * Take over the controls that are not the same in newer markup of the form. The others stay as they are, with
	 * whatever is being typed.
	 *
	 * @param html  Of the whole configurator.
	 * @param quote That made it necessary.
	 */
	replaceControls( html: string, quote: Quote ): void {
		this.signature = signatureOf( quote );
		const page = new DOMParser().parseFromString( html, 'text/html' );
		const fields = page.querySelector< HTMLElement >(
			'[data-cwchoice-fields]'
		);

		if ( ! fields ) {
			return;
		}

		const current = new Map(
			this.controls( this.fields ).map( ( control ) => [
				pathOf( control ),
				control,
			] )
		);
		const wanted = this.controls( fields ).map( ( control ) => {
			const old = current.get( pathOf( control ) );

			return old?.dataset.cwchoiceState === control.dataset.cwchoiceState
				? old
				: document.adoptNode( control );
		} );

		// A control that is moved loses the focus as well.
		const active = this.root.ownerDocument.activeElement;
		const id = active && this.fields.contains( active ) ? active.id : '';
		this.fields.replaceChildren( ...( wanted as Node[] ) );

		const old = this.revision();
		const revision = page.querySelector< HTMLInputElement >( REVISION );

		if ( old && revision ) {
			old.value = revision.value;
		} else if ( revision ) {
			this.part( 'hidden' ).append( document.adoptNode( revision ) );
		}

		if ( id !== '' ) {
			document.getElementById( id )?.focus( { preventScroll: true } );
		}
	}

	/** Open the attributes of the products that are chosen now, and close the others. */
	openAsks(): void {
		for ( const group of this.fields.querySelectorAll< HTMLFieldSetElement >(
			'[data-cwchoice-for]'
		) ) {
			const key = group.dataset.cwchoiceFor;
			const scope =
				group.closest( '.cwchoice-product' ) ??
				group.closest( '[data-cwchoice-control]' );
			const input = scope?.querySelector<
				HTMLInputElement | HTMLSelectElement
			>( '[data-cwchoice-input]' );
			const isChosen =
				input instanceof HTMLInputElement && input.type !== 'text'
					? input.checked
					: !! input?.value.trim() &&
						( key === '*' || input.value === key );

			group.hidden = ! isChosen;
			group.disabled = ! isChosen;
		}
	}

	/**
	 * @param quote Null while there is no price.
	 */
	showSummary( quote: Quote | null ): void {
		const summary = quote?.valid ? quote.summary : null;
		this.summary.hidden = ! summary;

		if ( ! summary ) {
			return;
		}

		this.part( 'lines' ).replaceChildren(
			...summary.lines.map( ( line ) => {
				const name = element( 'span', 'cwchoice-line__name' );
				name.append(
					line.label === '' || line.label === line.name
						? line.name
						: `${ line.label }: ${ line.name }`,
					' ',
					element(
						'span',
						'cwchoice-line__units',
						`×\u00a0${ line.units }`
					)
				);
				const item = element( 'li', 'cwchoice-line' );
				item.append(
					name,
					element( 'span', 'cwchoice-line__price', line.price ),
					...line.notes.map( ( note ) =>
						element( 'span', 'cwchoice-line__note', note )
					)
				);
				return item;
			} )
		);
		this.part( 'total' ).textContent = summary.total;
		this.part( 'suffix' ).textContent = summary.suffix;
	}

	/**
	 * Say above the form and at each control what is wrong.
	 *
	 * @param issues Empty to take everything back.
	 * @param listed Whether to list them above the form too.
	 */
	showIssues( issues: Issue[], listed: boolean ): void {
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
			const control = this.controlOf( issue.path );
			const place = control?.querySelector< HTMLElement >(
				':scope > [data-cwchoice-error]'
			);
			const input = control?.querySelector( '[data-cwchoice-input]' );

			if ( place && place.hidden ) {
				place.textContent = issue.message;
				place.hidden = false;
				input?.setAttribute( 'aria-invalid', 'true' );
			}

			if ( ! seen.has( issue.message ) ) {
				seen.add( issue.message );
				const item = element( 'li' );
				const target = control?.id || input?.id;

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
	}

	focusMessages(): void {
		this.messages.focus();
	}

	/**
	 * A line below the price.
	 *
	 * @param text   Empty for nothing.
	 * @param action What the shopper can do about it.
	 */
	showStatus( text: string, action?: HTMLElement ): void {
		this.status.replaceChildren(
			...( text === '' ? [] : [ element( 'span', '', text ) ] ),
			...( action ? [ ' ', action ] : [] )
		);
	}

	/**
	 * For screen readers, once the last change has settled.
	 *
	 * @param text What to say. The same text is not repeated.
	 */
	announce( text: string ): void {
		window.clearTimeout( this.timer );
		this.timer = window.setTimeout( () => {
			if ( text !== this.announced ) {
				this.announced = text;
				this.live.textContent = text;
			}
		}, QUIET_MS );
	}

	/**
	 * @param quote Current offer.
	 */
	announceTotal( quote: Quote ): void {
		const total = quote.summary?.total;

		if ( total ) {
			this.announce( this.texts.total.replace( '%s', () => total ) );
		}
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
		const place = CSS.escape( path );
		const attribute = this.fields.querySelector(
			`[name^="cwchoice[bindingAttributes][${ place }]"]`
		);
		const control =
			this.fields.querySelector< HTMLElement >(
				`[data-cwchoice-control="${ place }"]`
			) ?? attribute?.closest< HTMLElement >( '[data-cwchoice-control]' );

		return (
			control ??
			( path.includes( '/' )
				? this.controlOf( path.slice( 0, path.lastIndexOf( '/' ) ) )
				: null )
		);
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
