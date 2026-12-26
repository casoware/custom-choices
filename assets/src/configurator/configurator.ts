import { announceAdd } from './cart-events';
import { EVENT_VERSION } from './ready';
import { toSelection, type Selection } from './fields';
import { takeCounted } from './kit/box';
import { OpenRequest, type Operation } from './request';
import {
	isFinal,
	Server,
	Unavailable,
	type Config,
	type Issue,
	type Quote,
} from './server';
import { isAboutHost, View } from './view';

/** Time without a further change before a price is asked for. */
const DELAY_MS = 300;

/** Times that new markup may change the choices and need another price, before the script gives up. */
const MAX_ROUNDS = 5;

/** Nothing is wrong with these before the shopper wants to buy; something is still open. */
const OPEN = new Set( [ 'required', 'missing_attribute', 'selection_count' ] );

/**
 * The message to read first: when no choice helps, that one.
 *
 * @param issues Of an offer.
 */
const firstOf = ( issues: Issue[] ): string =>
	( issues.find( ( { soldOut } ) => soldOut ) ?? issues[ 0 ] )?.message ?? '';

/** One product form with choices: it keeps the price up to date and puts the build into the cart. */
export class Configurator {
	private readonly server: Server;
	private readonly view: View;
	private readonly request: OpenRequest;
	private sequence = 0;
	private timer = 0;
	private abort = new AbortController();

	/** The price of the choices in the form now; null while it is not known. */
	private quote: Quote | null = null;
	private quotedAt = 0;
	private pending: Promise< Quote | null > | null = null;
	private wantsToBuy = false;
	private isSubmitting = false;
	private isClosed = false;
	private last = '';

	/** The variation that has no options, as in host(); at first, that none is chosen. */
	private plain = '';

	/** While WooCommerce gets the form, to sell the product itself. */
	private isPassing = false;
	private submitter: HTMLElement | null = null;

	/**
	 * What the shopper wanted to buy before WooCommerce had found the variation of the chosen attributes. It looks for
	 * it only after the page has opened, and may have to ask the shop. The press counts until the choices change.
	 */
	private early = '';

	/**
	 * @param root   Element of the configurator.
	 * @param form   Of WooCommerce, around it.
	 * @param config From the page.
	 */
	constructor(
		private readonly root: HTMLElement,
		private readonly form: HTMLFormElement,
		private readonly config: Config
	) {
		this.server = new Server( config );
		this.request = new OpenRequest( config.requestPrefix );
		this.view = new View( root, config.texts );
		// A browser can bring back what was chosen before a reload.
		this.view.openAsks();
		this.last = this.body();
		this.closeButtons( this.view.showSoldOut( this.hasVariation ) );

		for ( const type of [ 'click', 'input', 'change' ] ) {
			form.addEventListener(
				type,
				( { target } ) => this.view.follow( target ),
				{ capture: true }
			);
		}

		form.addEventListener( 'input', ( { target } ) => {
			takeCounted( target );
			this.changed();
		} );
		form.addEventListener( 'change', () => this.changed() );

		// The fields have their new values only after these events: a reset comes before it is done, and the buttons
		// beside the quantity of the Add to Cart + Options block report a change before they write the number.
		for ( const type of [ 'change', 'reset' ] ) {
			form.addEventListener( type, () =>
				window.setTimeout( () => this.changed() )
			);
		}

		// First in line, because WooCommerce would add the product without its choices.
		form.addEventListener( 'submit', ( event ) => this.submit( event ), {
			capture: true,
		} );

		// Both variation selectors of WooCommerce write the variation into hidden fields without any DOM event.
		new MutationObserver( () => this.changed() ).observe( form, {
			attributeFilter: [ 'value' ],
			subtree: true,
		} );

		// The back button can bring the page back as it was left.
		window.addEventListener( 'pageshow', ( { persisted } ) => {
			if ( persisted ) {
				this.view.showStatus( '' );
			}
		} );

		if ( config.quotesAtStart ) {
			this.schedule();
		}
	}

	private get group(): string {
		return this.field( 'cwchoice_group' );
	}

	private field( name: string ): string {
		const value = new FormData( this.form ).get( name );
		return typeof value === 'string' ? value : '';
	}

	private selection(): Selection {
		return toSelection( new FormData( this.form ), this.config.numbers );
	}

	private body(): string {
		return JSON.stringify( this.selection() );
	}

	/** What the shopper chose. The variation is not part of it, because it follows from the attributes. */
	private choices(): string {
		return JSON.stringify( {
			...this.selection(),
			variationId: undefined,
		} );
	}

	private get hasVariation(): boolean {
		return Boolean( this.selection().variationId );
	}

	/** What decides which options there are; empty while nothing of it is chosen. */
	private host(): string {
		const { variationId, attributes } = this.selection();
		return variationId || attributes
			? JSON.stringify( [ variationId, attributes ] )
			: '';
	}

	/** Whether WooCommerce sells what is chosen now, because there are no options for it. */
	private get isPlain(): boolean {
		return (
			! this.view.hasOptions &&
			this.group === '' &&
			this.host() === this.plain
		);
	}

	private changed(): void {
		this.view.openAsks();
		const body = this.body();

		// Several events tell of one change, and some of none.
		if ( body === this.last ) {
			return;
		}

		this.last = body;
		this.view.followVariation( this.hasVariation );
		this.early = this.early === this.choices() ? this.early : '';
		this.emit( 'changed', { selection: JSON.parse( body ) } );

		if ( this.quote ) {
			this.emit( 'invalidated' );
		}

		this.quote = null;
		this.schedule();

		if ( this.early !== '' && ! this.isSubmitting ) {
			this.buy();
		}
	}

	private schedule(): void {
		this.cancel();
		this.view.setBusy( true );
		this.timer = window.setTimeout( () => {
			this.refresh().catch( ( error ) => this.fail( error ) );
		}, DELAY_MS );
	}

	/** Whatever is on its way belongs to older choices. */
	private cancel(): void {
		window.clearTimeout( this.timer );
		this.abort.abort();
		this.abort = new AbortController();
		this.pending = null;
		this.sequence++;
	}

	/**
	 * The price of the choices in the form, asked for if necessary. Null when they changed in the meantime, or when there
	 * is nothing to choose: see isPlain.
	 */
	private settle(): Promise< Quote | null > {
		const lifetime = ( this.quote?.ttlSeconds ?? 0 ) * 1000;

		if ( this.quote && Date.now() - this.quotedAt < lifetime ) {
			return Promise.resolve( this.quote );
		}

		if ( ! this.pending ) {
			this.cancel();
			return this.refresh();
		}

		return this.pending;
	}

	private refresh(): Promise< Quote | null > {
		window.clearTimeout( this.timer );
		const request = this.ask( this.sequence, this.abort.signal );
		this.pending = request;
		return request.finally( () => {
			if ( this.pending === request ) {
				this.pending = null;
			}
		} );
	}

	private async ask(
		sequence: number,
		signal: AbortSignal
	): Promise< Quote | null > {
		this.view.setBusy( true );

		for ( let round = 0; round < MAX_ROUNDS; round++ ) {
			let quote: Quote;

			try {
				if ( ! this.view.hasOptions && this.host() !== this.plain ) {
					await this.renew( null, sequence, signal );

					if ( sequence !== this.sequence ) {
						return null;
					}
				}

				if ( this.isPlain ) {
					this.showPlain();
					return null;
				}

				quote = await this.server.quote(
					this.selection(),
					sequence,
					this.group,
					signal
				);

				if ( sequence !== this.sequence ) {
					return null;
				}

				if ( this.view.isOutdated( quote ) ) {
					const before = this.body();
					await this.renew( quote, sequence, signal );

					if ( sequence !== this.sequence ) {
						return null;
					}

					// An answer went away with its control, or the shop published other options.
					if ( this.last !== before ) {
						continue;
					}
				}
			} catch ( error ) {
				if ( sequence !== this.sequence ) {
					return null;
				}
				throw error;
			}

			this.quote = quote;
			this.quotedAt = Date.now();
			this.show( quote, this.view.settleRemoved() );
			return quote;
		}

		throw new Unavailable( 'network' );
	}

	/**
	 * Take over the options that the shop has for what is chosen now, unless that changes in the meantime.
	 *
	 * @param quote    That made it necessary; null when the form had no options.
	 * @param sequence Of the choices.
	 * @param signal   Ends the request.
	 */
	private async renew(
		quote: Quote | null,
		sequence: number,
		signal: AbortSignal
	): Promise< void > {
		const html = await this.server.form(
			new FormData( this.form ),
			signal
		);

		if ( sequence !== this.sequence ) {
			return;
		}

		this.view.replaceControls( html, quote, this.group !== '' );
		this.view.openAsks();
		this.last = this.body();

		if ( ! this.view.hasOptions ) {
			this.plain = this.host();
		}
	}

	/** Without options, the page looks like that of any other product. */
	private showPlain(): void {
		this.view.setBusy( false );
		this.view.showSummary( null );
		this.view.showIssues( [], false );
		this.view.showStatus( '' );
		this.closeButtons(
			this.view.showSoldOut( this.hasVariation ) ||
				this.view.isSaidByShop()
		);
		this.view.announce( '', this.view.settleRemoved() );
	}

	/**
	 * @param quote   Current offer.
	 * @param removed What the form had to leave out for it, to be read together with the price.
	 */
	private show( quote: Quote, removed = '' ): void {
		// Said beside the attributes already, and then nothing that is still open matters.
		const isSoldOut =
			this.view.showSoldOut( this.hasVariation ) ||
			this.view.isSaidByShop();
		const issues = quote.issues.filter(
			( issue ) =>
				! isSoldOut ||
				! (
					isAboutHost( issue ) ||
					( OPEN.has( issue.error ) && ! issue.soldOut )
				)
		);
		const wrong = issues.filter(
			( { error } ) => this.wantsToBuy || ! OPEN.has( error )
		);

		this.view.setBusy( false );
		this.view.showSummary( quote );

		const placed = this.view.showIssues( wrong, this.wantsToBuy );
		const first = firstOf( issues );

		// The line near the button is for what has no place of its own.
		this.view.showStatus(
			this.wantsToBuy
				? ''
				: firstOf( issues.filter( ( issue ) => ! placed.has( issue ) ) )
		);
		this.closeButtons(
			isSoldOut || quote.issues.some( ( { soldOut } ) => soldOut )
		);

		this.view.announce(
			[
				this.view.boxCount(),
				quote.valid ? this.view.totalOf( quote ) : first,
			]
				.filter( Boolean )
				.join( '. ' ),
			removed
		);

		this.emit( 'quote', { quote } );
	}

	/**
	 * Nothing that the shopper could choose helps, and the page says why. A later price can open the buttons again.
	 *
	 * @param isClosed Whether a part is missing that is needed.
	 */
	private closeButtons( isClosed: boolean ): void {
		if ( this.isClosed === isClosed ) {
			return;
		}

		this.isClosed = isClosed;

		for ( const button of this.form.querySelectorAll< HTMLButtonElement >(
			'[type="submit"]'
		) ) {
			button.disabled = isClosed;
		}
	}

	private submit( event: SubmitEvent ): void {
		if ( this.isPassing ) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();
		this.submitter = event.submitter;

		if ( ! this.isSubmitting ) {
			this.buy();
		}
	}

	private async buy(): Promise< void > {
		this.isSubmitting = true;
		this.wantsToBuy = true;
		this.view.showStatus( this.config.texts.busy );
		const hadOptions = this.view.hasOptions;

		try {
			this.early = this.hasVariation ? '' : this.choices();
			let quote = await this.settle();

			if ( ! quote && this.early !== '' && ! this.isPlain ) {
				this.early = '';
				quote = await this.settle();
			}

			if ( this.isPlain ) {
				this.early = '';
				await this.pass();
			} else if ( quote?.valid && ! hadOptions ) {
				// The options came with this press. The shopper sees them, and their price, before anything is bought.
				this.early = '';
				this.wantsToBuy = false;
				this.show( quote );
			} else if ( ! quote ) {
				// The shopper went on choosing. The next price tells what is open.
				this.view.showStatus( '' );
			} else if ( quote.valid ) {
				this.early = '';
				await this.commit( quote );
			} else {
				this.show( quote );
				this.view.focusMessages();
			}
		} catch ( error ) {
			this.early = '';
			this.fail( error, () => this.buy() );
		} finally {
			this.isSubmitting = false;
		}
	}

	/** Without options for what is chosen, WooCommerce sells the product itself, as if this script were not there. */
	private async pass(): Promise< void > {
		const plain = {
			op: 'add' as const,
			selection: this.body(),
			quoteFingerprint: '',
		};

		if ( await this.hasArrived( plain ) ) {
			return;
		}

		// A form does nothing when it is submitted again before the event of its button has ended.
		await new Promise( ( resolve ) => window.setTimeout( resolve ) );

		this.wantsToBuy = false;
		this.view.showStatus( '' );

		// With one of these fields, the plugin would take the form for a build.
		const fields = [
			...this.form.querySelectorAll< HTMLInputElement >(
				'input[name^="cwchoice"]:enabled'
			),
		];
		fields.forEach( ( field ) => ( field.disabled = true ) );
		this.isPassing = true;

		try {
			this.form.requestSubmit( this.submitter );
		} finally {
			this.isPassing = false;
			fields.forEach( ( field ) => ( field.disabled = false ) );
		}
	}

	private async commit( quote: Quote ): Promise< void > {
		const group = this.group;
		const wish: Omit< Operation, 'requestId' > = {
			op: group ? 'replace' : 'add',
			// As text, because the Store API would turn empty objects into lists.
			selection: this.body(),
			quoteFingerprint: quote.quoteFingerprint ?? '',
			...( group
				? {
						groupId: group,
						groupVersion: Number(
							this.field( 'cwchoice_version' )
						),
					}
				: {} ),
		};

		if ( await this.hasArrived( wish ) ) {
			return;
		}

		const answer = await this.server.operate(
			this.request.for( wish ),
			() => this.tell( this.config.texts.again )
		);

		if ( isFinal( answer ) ) {
			this.request.settle();
		}

		if ( ! answer.done ) {
			// Another tab changed the group. The shopper reads that, and the next attempt is about what is there now.
			const now = answer.groups.find( ( { id } ) => id === group );
			const version = this.form.elements.namedItem( 'cwchoice_version' );

			if ( now && version instanceof HTMLInputElement ) {
				version.value = String( now.version );
			}

			// The offer is another one now. The shopper sees it before anything is bought.
			this.quote = null;
			this.cancel();
			await this.refresh();
			this.view.showStatus( '', ...( group ? [ this.cartLink() ] : [] ) );
			this.view.showIssues( answer.issues, true );
			this.view.focusMessages();
			return;
		}

		this.wantsToBuy = false;
		this.emit( 'committed', { selection: JSON.parse( wish.selection ) } );

		if ( group || this.config.opensCart ) {
			window.location.assign( this.config.cartUrl );
			return;
		}

		await announceAdd( this.config );
		this.view.showIssues( [], false );
		this.view.dropChanges();
		this.tell( this.config.texts.added, this.cartLink() );
	}

	/**
	 * The shopper has changed the choices after an attempt to buy the ones before, of which nobody knows whether it
	 * arrived. If it did, they hear that first, and do not buy a second product by mistake.
	 *
	 * @param wish What the shopper wants now.
	 */
	private async hasArrived(
		wish: Omit< Operation, 'requestId' >
	): Promise< boolean > {
		const earlier = this.request.otherThan( wish );

		if ( ! earlier ) {
			return false;
		}

		const groups = await this.server.groups();
		this.request.settle();

		if (
			! groups.some(
				( { requestId } ) => requestId === earlier.requestId
			)
		) {
			return false;
		}

		this.wantsToBuy = false;
		await announceAdd( this.config );
		this.tell( this.config.texts.earlier, this.cartLink() );
		return true;
	}

	private cartLink(): HTMLElement {
		const link = document.createElement( 'a' );
		link.href = this.config.cartUrl;
		link.textContent = this.config.texts.viewCart;
		return link;
	}

	private tell( text: string, ...actions: HTMLElement[] ): void {
		this.view.showStatus( text, ...actions );
		this.view.announce( text );
	}

	/**
	 * Nothing is lost: the form keeps its choices, and a second attempt repeats the same request.
	 *
	 * @param error Whatever went wrong.
	 * @param again What to try once more. A new price when it is not given.
	 */
	private fail( error: unknown, again?: () => void ): void {
		const reason = error instanceof Unavailable ? error.reason : 'network';
		const { texts } = this.config;
		const mayHaveArrived = again && this.request.isOpen;
		const retry = document.createElement( 'button' );
		retry.type = 'button';
		retry.className = 'cwchoice-retry';
		retry.textContent = texts.retry;
		retry.addEventListener( 'click', () => {
			if ( again ) {
				again();
			} else {
				this.view.showStatus( '' );
				this.schedule();
			}
		} );

		this.view.setBusy( false );
		this.tell(
			reason === 'network' && mayHaveArrived
				? texts.unsure
				: texts[ reason ],
			...( reason === 'login' ? [] : [ retry ] ),
			...( mayHaveArrived ? [ this.cartLink() ] : [] )
		);
	}

	private emit( name: string, detail: object = {} ): void {
		this.root.dispatchEvent(
			new CustomEvent( `cwchoice:${ name }`, {
				bubbles: true,
				detail: { version: EVENT_VERSION, ...detail },
			} )
		);
	}
}
