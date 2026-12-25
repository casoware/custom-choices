import { __ } from '@wordpress/i18n';
import { statusLabels } from '../editor/labels';
import { listDefinitions, type ListItem } from '../editor/session/api';
import { button, element, openDialog } from './dom';

/** Between two keys, before the server is asked. */
const PAUSE = 250;

const PER_PAGE = 20;

/**
 * A dialog that finds a definition by its title.
 *
 * @param title
 * @param label  Of the button of each definition.
 * @param choose Returns what to say, or null to close the dialog.
 */
export function chooseDefinition(
	title: string,
	label: string,
	choose: ( item: ListItem ) => Promise< string | null >
): void {
	const search = element( 'input', { type: 'search', maxlength: '200' } );
	const list = element( 'ul', { class: 'cwchoice-rows' } );
	const said = element( 'p', { role: 'status', class: 'cwchoice-said' } );
	const more = button(
		__( 'Show more', 'casoware-custom-choices' ),
		() => void load( page + 1 )
	);
	let page = 1;
	let asked: AbortController | undefined;
	let timer = 0;

	const dialog = openDialog(
		title,
		element(
			'label',
			{ class: 'cwchoice-search' },
			element( 'span', {}, __( 'Title', 'casoware-custom-choices' ) ),
			search
		),
		said,
		list,
		element(
			'div',
			{ class: 'cwchoice-dialog__buttons' },
			more,
			button( __( 'Close', 'casoware-custom-choices' ), () =>
				dialog.close()
			)
		)
	);

	const row = ( item: ListItem ) => {
		const name = item.title || item.key;
		const act = button( label, () => void run() );
		const run = async () => {
			act.disabled = true;

			try {
				const text = await choose( item );

				if ( text === null ) {
					dialog.close();
				} else {
					said.textContent = text;
				}
			} catch ( error ) {
				said.textContent = messageOf( error );
			}

			act.disabled = false;

			// The browser took the focus from the closed button.
			if ( dialog.open ) {
				act.focus();
			}
		};
		act.setAttribute( 'aria-label', `${ label }: ${ name }` );
		return element(
			'li',
			{},
			element(
				'div',
				{ class: 'cwchoice-rows__head' },
				element( 'strong', {}, name ),
				badge( item.status ),
				element(
					'span',
					{ class: 'cwchoice-quiet' },
					item.targets.map( ( target ) => target.name ).join( ', ' )
				)
			),
			act
		);
	};

	const load = async ( next: number ) => {
		asked?.abort();
		asked = new AbortController();
		const { signal } = asked;
		dialog.setAttribute( 'aria-busy', 'true' );

		try {
			const answer = await listDefinitions(
				{
					search: search.value.trim(),
					page: next,
					perPage: PER_PAGE,
					orderby: 'title',
					order: 'asc',
				},
				signal
			);
			page = next;

			if ( next === 1 ) {
				list.replaceChildren();
				list.inert = false;
			}

			const rows = answer.items
				.filter( ( { status } ) => status !== 'trashed' )
				.map( row );
			const isPressed = more === more.ownerDocument.activeElement;
			list.append( ...rows );
			more.hidden = next >= answer.pages;

			if ( isPressed && more.hidden ) {
				( rows[ 0 ]?.querySelector( 'button' ) ?? search ).focus();
			}

			said.textContent =
				list.childElementCount > 0
					? ''
					: __( 'Nothing found.', 'casoware-custom-choices' );
		} catch ( error ) {
			if ( signal.aborted ) {
				return;
			}

			if ( next === 1 ) {
				list.replaceChildren();
				list.inert = false;
			}

			said.textContent = messageOf( error );
		}

		dialog.removeAttribute( 'aria-busy' );
	};

	search.addEventListener( 'input', () => {
		window.clearTimeout( timer );
		asked?.abort();
		// The rows that are there belong to another text, and take no clicks and no keys until the answer comes.
		list.inert = true;
		more.hidden = true;
		dialog.setAttribute( 'aria-busy', 'true' );
		timer = window.setTimeout( () => void load( 1 ), PAUSE );
	} );
	dialog.addEventListener( 'close', () => {
		window.clearTimeout( timer );
		asked?.abort();
	} );
	more.hidden = true;
	search.focus();
	void load( 1 );
}

export const badge = ( status: ListItem[ 'status' ] ) =>
	element(
		'span',
		{ class: `cwchoice-badge is-${ status }` },
		statusLabels()[ status ]
	);

export const messageOf = ( error: unknown ): string =>
	error instanceof Error
		? error.message
		: __( 'The server did not answer.', 'casoware-custom-choices' );
