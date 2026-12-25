import { __ } from '@wordpress/i18n';
import './style.scss';
import { unitsWith } from './units';

/** What PHP prints for the order screen. */
declare global {
	interface Window {
		cwchoiceRefund: { url: string };
		jQuery?: ( target: Element ) => { trigger: ( name: string ) => void };
	}
}

interface Answer {
	html?: string;
	error?: string;
}

type Fields = Record< string, string >;

const ITEMS = 'woocommerce-order-items';

/** The panel of one order. WooCommerce prints the items again after each change, and the panel goes with them. */
class Panel {
	private readonly root = document.createElement( 'section' );
	private readonly form = document.createElement( 'div' );
	private readonly preview = document.createElement( 'div' );
	private readonly message = document.createElement( 'p' );

	/** Fields of the preview on the screen, which a confirmation repeats. */
	private chosen: Fields = {};

	/** One for each preview: the same confirmation again is the same refund. */
	private request = '';
	private isBusy = false;

	constructor(
		private readonly button: HTMLElement,
		private readonly row: HTMLElement
	) {
		this.root.className = 'wc-order-data-row cwchoice-refund';
		this.root.setAttribute( 'aria-label', button.textContent ?? '' );
		this.message.setAttribute( 'role', 'alert' );
		this.message.className = 'cwchoice-refund-error';
		this.root.append( this.message, this.form, this.preview );
		this.root.addEventListener( 'click', ( { target } ) => {
			const action = ( target as Element ).closest< HTMLElement >(
				'[data-cwchoice-do]'
			);

			if ( action ) {
				void this.act( action );
			}
		} );
		this.root.addEventListener( 'input', ( { target } ) =>
			this.follow( target )
		);
		this.root.addEventListener( 'change', ( { target } ) =>
			this.change( target )
		);
		this.root.addEventListener( 'keydown', ( event ) => {
			// The panel is inside the form of the order, and Enter would save that.
			if (
				event.key === 'Enter' &&
				event.target instanceof HTMLInputElement
			) {
				event.preventDefault();
				void this.show();
			}
		} );
	}

	async open(): Promise< void > {
		if ( await this.load() ) {
			this.row.hidden = true;
			this.row.after( this.root );
			this.button.setAttribute( 'aria-expanded', 'true' );
			this.enter( this.form );
		}
	}

	private close(): void {
		this.root.remove();
		this.row.hidden = false;
		this.button.setAttribute( 'aria-expanded', 'false' );
		this.button.focus();
	}

	private async act( target: HTMLElement ): Promise< void > {
		const { dataset } = target;

		switch ( dataset.cwchoiceDo ) {
			case 'preview':
				return this.show();
			case 'confirm':
				return this.confirm( dataset.cwchoiceGateway ?? '0' );
			case 'settle':
				return this.settle( target, dataset.cwchoiceVerdict ?? '' );
			case 'back':
				this.say( '' );
				return this.enter( this.form );
			case 'reload':
				return window.location.reload();
			default:
				return this.close();
		}
	}

	private async load( group = '' ): Promise< boolean > {
		const { html, error } = await this.ask( { do: 'form', group } );
		this.say( error ?? '' );

		if ( html ) {
			this.form.innerHTML = html;
			this.arrange();
		} else if ( error && ! this.root.isConnected ) {
			this.form.replaceChildren();
			this.row.after( this.root );
		}

		return html !== undefined;
	}

	private async show(): Promise< void > {
		const fields = this.fields();

		if ( this.place( await this.ask( { ...fields, do: 'preview' } ) ) ) {
			this.chosen = fields;
			this.request = Array.from(
				window.crypto.getRandomValues( new Uint8Array( 16 ) ),
				( byte ) => byte.toString( 16 ).padStart( 2, '0' )
			).join( '' );
		}
	}

	private async confirm( gateway: string ): Promise< void > {
		const version =
			this.preview.querySelector< HTMLElement >(
				'[data-cwchoice-version]'
			)?.dataset.cwchoiceVersion ?? '';
		this.place(
			await this.ask( {
				...this.chosen,
				do: 'confirm',
				version,
				gateway,
				request: this.request,
			} )
		);
	}

	/**
	 * Say what became of a refund that was interrupted.
	 *
	 * @param button  In the text about that refund.
	 * @param verdict
	 */
	private async settle( button: HTMLElement, verdict: string ) {
		const attempt =
			button.closest< HTMLElement >( '[data-cwchoice-attempt]' )?.dataset
				.cwchoiceAttempt ?? '';
		this.place(
			await this.ask( {
				do: 'settle',
				group: this.value( 'group' ),
				attempt,
				verdict,
			} )
		);
	}

	/**
	 * Show an answer. With an error, its markup is the form as it is now.
	 *
	 * @param answer
	 * @param answer.html
	 * @param answer.error
	 * @return Whether it was the next step.
	 */
	private place( { html, error }: Answer ): boolean {
		this.say( error ?? '' );

		if ( html && error ) {
			this.form.innerHTML = html;
			this.arrange();
			this.enter( this.form );
		} else if ( html ) {
			this.preview.innerHTML = html;
			this.enter( this.preview );
		}

		return html !== undefined && error === undefined;
	}

	/**
	 * Without an answer nobody knows what became of a confirmation. The preview stays, and its button asks for the same
	 * refund again.
	 *
	 * @param fields
	 */
	private async ask( fields: Fields ): Promise< Answer > {
		if ( this.isBusy ) {
			return {};
		}

		this.busy( true );

		try {
			const answer = await fetch( window.cwchoiceRefund.url, {
				method: 'POST',
				body: new URLSearchParams( {
					...fields,
					action: 'cwchoice_refund',
					order: this.button.dataset.order ?? '',
					_ajax_nonce: this.button.dataset.nonce ?? '',
				} ),
			} );

			if ( answer.status === 403 ) {
				return {
					error: __(
						'You cannot refund this order any more. Reload the page.',
						'casoware-custom-choices'
					),
				};
			}

			return ( await answer.json() ) as Answer;
		} catch {
			return {
				error: __(
					'The shop did not answer. Try the same again; nothing is refunded twice.',
					'casoware-custom-choices'
				),
			};
		} finally {
			this.busy( false );
		}
	}

	private fields(): Fields {
		const units: Record< string, number > = {};

		for ( const field of this.units() ) {
			units[ field.dataset.cwchoiceUnits ?? '' ] = Number( field.value );
		}

		return {
			group: this.value( 'group' ),
			way: this.way(),
			units: JSON.stringify( units ),
			amount: this.value( 'amount' ),
			reason: this.value( 'reason' ),
			restock: this.find< HTMLInputElement >( '[data-cwchoice-restock]' )
				?.checked
				? '1'
				: '0',
		};
	}

	/**
	 * Parts that no unit of the main product is complete without come back with it.
	 *
	 * @param target
	 */
	private follow( target: EventTarget | null ): void {
		const [ host ] = this.units();

		if ( ! host || target !== host || host.dataset.cwchoiceEach ) {
			return;
		}

		for ( const part of this.units() ) {
			if ( part.dataset.cwchoiceEach ) {
				part.value = String(
					unitsWith(
						Number( host.value ),
						Number( host.max ),
						Number( part.dataset.cwchoiceEach ),
						Number( part.max )
					)
				);
			}
		}
	}

	private change( target: EventTarget | null ): void {
		if ( target instanceof HTMLSelectElement ) {
			void this.load( target.value ).then( () =>
				this.find< HTMLElement >( '[data-cwchoice-group]' )?.focus()
			);
		} else if (
			target instanceof HTMLInputElement &&
			target.type === 'radio'
		) {
			for ( const way of this.ways() ) {
				way.checked = way === target;
			}

			this.arrange();
		}
	}

	/** Only the fields of the chosen way can be filled in. */
	private arrange(): void {
		// A refund that was interrupted since the page was loaded.
		if ( this.find( '[data-cwchoice-attempt]' ) ) {
			this.button.dataset.cwchoiceInterrupted = '1';
		}

		const way = this.way();
		const amount = this.find< HTMLInputElement >(
			'[data-cwchoice-amount]'
		);
		const restock = this.find< HTMLInputElement >(
			'[data-cwchoice-restock]'
		);

		for ( const field of this.units() ) {
			field.disabled = way !== 'units' || field.max === '0';
		}

		if ( amount ) {
			amount.disabled = way !== 'amount';
		}

		if ( restock ) {
			restock.disabled = way === 'amount';
		}

		window.jQuery?.( document.body ).trigger( 'init_tooltips' );
	}

	private enter( part: HTMLElement ): void {
		this.form.hidden = part !== this.form;
		this.preview.hidden = part !== this.preview;
		window.jQuery?.( document.body ).trigger( 'init_tooltips' );
		part.querySelector( 'h3' )?.focus();
	}

	private say( text: string ): void {
		this.message.textContent = text;
	}

	private busy( isBusy: boolean ): void {
		this.isBusy = isBusy;
		this.root.setAttribute( 'aria-busy', String( isBusy ) );
	}

	private value( name: string ): string {
		return (
			this.find< HTMLInputElement | HTMLSelectElement >(
				`[data-cwchoice-${ name }]`
			)?.value ?? ''
		);
	}

	private way(): string {
		return this.ways().find( ( { checked } ) => checked )?.value ?? '';
	}

	private ways(): HTMLInputElement[] {
		return [
			...this.form.querySelectorAll< HTMLInputElement >(
				'[data-cwchoice-way]'
			),
		];
	}

	private units(): HTMLInputElement[] {
		return [
			...this.form.querySelectorAll< HTMLInputElement >(
				'[data-cwchoice-units]'
			),
		];
	}

	private find< E extends Element >( selector: string ): E | null {
		return this.form.querySelector< E >( selector );
	}
}

/**
 * WooCommerce refunds line by line and knows nothing about the parts of a configured product, so its refund says where
 * they come back together. It knows nothing about an interrupted refund either, whose money it would return again.
 *
 * @param box  The items of the order.
 * @param open The button of our refund.
 */
function hint( box: HTMLElement, open: HTMLElement ): void {
	const row = box.querySelector< HTMLElement >( '.wc-order-refund-items' );

	if ( ! row ) {
		return;
	}

	// Written anew each time: a refund may have been interrupted since.
	row.querySelector( '.cwchoice-refund-hint' )?.remove();

	const text = document.createElement( 'p' );
	const button = document.createElement( 'button' );

	text.className = 'cwchoice-refund-hint';

	if ( open.dataset.cwchoiceInterrupted === '1' ) {
		const warning = document.createElement( 'strong' );

		text.classList.add( 'cwchoice-refund-hint-interrupted' );
		warning.textContent = __(
			'A refund through the payment provider was interrupted, and the money may have been returned already. Settle it in "Refund configured product" before anybody refunds the same money here.',
			'casoware-custom-choices'
		);
		text.append( warning, document.createElement( 'br' ) );
	}

	text.append(
		`${ __(
			'This refund returns only the lines that you fill in. The parts of a configured product do not come back with its main product, neither to the stock nor in the money.',
			'casoware-custom-choices'
		) } `
	);
	button.type = 'button';
	button.className = 'button-link';
	button.textContent = open.textContent;
	button.addEventListener( 'click', () => {
		row.querySelector< HTMLElement >( '.cancel-action' )?.click();
		open.click();
	} );
	text.append( button );
	row.prepend( text );
}

document.getElementById( ITEMS )?.addEventListener( 'click', ( { target } ) => {
	const box = document.getElementById( ITEMS );
	const ours = box?.querySelector< HTMLElement >( '.cwchoice-refund-open' );

	if ( box && ours && ( target as Element ).closest( '.refund-items' ) ) {
		hint( box, ours );
	}

	const button = ( target as Element ).closest< HTMLElement >(
		'.cwchoice-refund-open'
	);
	const row = button?.closest< HTMLElement >( '.wc-order-data-row' );

	if ( button && row && button.getAttribute( 'aria-busy' ) !== 'true' ) {
		button.setAttribute( 'aria-busy', 'true' );
		void new Panel( button, row )
			.open()
			.finally( () => button.removeAttribute( 'aria-busy' ) );
	}
} );
