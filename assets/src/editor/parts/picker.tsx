import { Button, Modal, Spinner } from '@wordpress/components';
import { useId, useRef, useState } from '@wordpress/element';
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ApiError } from '../session/error';
import type { Found } from '../session/catalog';
import { useOnChange } from './context';

type Search< T > = (
	text: string,
	page: number,
	signal: AbortSignal
) => Promise< Found< T > >;

const PAUSE = 250;

export interface Results< T > {
	items: T[];
	hasMore: boolean;
	isBusy: boolean;
	/** Whether the items belong to another text than the one that is there now. */
	isStale: boolean;
	error: string;
	more: () => void;
}

/**
 * The results of a search that follows what somebody types. Only the last request counts.
 *
 * @param search Asks the server.
 * @param text   What was typed.
 */
export function useSearch< T >(
	search: Search< T >,
	text: string
): Results< T > {
	const [ found, setFound ] = useState< Found< T > & { of: string } >( {
		items: [],
		hasMore: false,
		of: text,
	} );
	const [ page, setPage ] = useState( 1 );
	const [ isBusy, setBusy ] = useState( true );
	const [ error, setError ] = useState( '' );
	const last = useRef( text );

	if ( last.current !== text ) {
		last.current = text;
		setPage( 1 );
	}

	useOnChange( `${ page } ${ text }`, () => {
		const abort = new AbortController();
		const timer = setTimeout(
			async () => {
				setBusy( true );
				setError( '' );

				try {
					const next = await search( text, page, abort.signal );

					if ( ! abort.signal.aborted ) {
						setFound( ( { items } ) => ( {
							items:
								page === 1
									? next.items
									: [ ...items, ...next.items ],
							hasMore: next.hasMore,
							of: text,
						} ) );
						setBusy( false );
					}
				} catch ( reason ) {
					if ( ! abort.signal.aborted ) {
						setError(
							reason instanceof ApiError
								? reason.message
								: __(
										'The server did not answer.',
										'casoware-custom-choices'
									)
						);

						if ( page === 1 ) {
							setFound( { items: [], hasMore: false, of: text } );
						}

						setBusy( false );
					}
				}
			},
			text === '' || page > 1 ? 0 : PAUSE
		);

		return () => {
			clearTimeout( timer );
			abort.abort();
		};
	} );

	const { items, hasMore, of } = found;
	const isStale = of !== text;

	return {
		items,
		hasMore,
		isBusy: isBusy || isStale,
		isStale,
		error,
		more: () => setPage( ( now ) => now + 1 ),
	};
}

const countText = ( count: number, hasMore: boolean ) =>
	hasMore
		? sprintf(
				/* translators: %d: number of results. */
				_n(
					'The first %d result',
					'The first %d results',
					count,
					'casoware-custom-choices'
				),
				count
			)
		: sprintf(
				/* translators: %d: number of results. */
				_n(
					'%d result',
					'%d results',
					count,
					'casoware-custom-choices'
				),
				count
			);

export const ResultList = < T extends { id: number | string } >( {
	results: { items, hasMore, isBusy, isStale, error, more },
	children,
}: {
	results: Results< T >;
	children: ( item: T ) => ReactNode;
} ) => (
	<>
		<div className="cwchoice-picker__state" role="status">
			{ isBusy && <Spinner /> }
			{ ! isBusy &&
				( error ||
					( items.length === 0
						? __( 'Nothing found.', 'casoware-custom-choices' )
						: countText( items.length, hasMore ) ) ) }
		</div>
		<ul
			className="cwchoice-picker__results"
			aria-busy={ isStale }
			// Rows of an earlier search take no clicks and no keys. As a property, React would not write it in every version.
			ref={ ( list ) => {
				list?.toggleAttribute( 'inert', isStale );
			} }
		>
			{ items.map( ( item ) => (
				<li key={ item.id }>{ children( item ) }</li>
			) ) }
		</ul>
		{ hasMore && ! isBusy && (
			<Button variant="secondary" size="compact" onClick={ more }>
				{ __( 'Show more', 'casoware-custom-choices' ) }
			</Button>
		) }
	</>
);

/**
 * A dialog with a search field and its results.
 *
 * @param props
 * @param props.title
 * @param props.label    Of the search field.
 * @param props.search   Asks the server.
 * @param props.note     What the last choice did, when the dialog stays open.
 * @param props.onClose
 * @param props.action   Stands beside the field and gets what was typed.
 * @param props.children Draws one result.
 */
export function Picker< T extends { id: number | string } >( {
	title,
	label,
	search,
	note = '',
	onClose,
	action,
	children,
}: {
	title: string;
	label: string;
	search: Search< T >;
	note?: string;
	onClose: () => void;
	action?: ( ( text: string ) => ReactNode ) | undefined;
	children: ( item: T ) => ReactNode;
} ) {
	const id = useId();
	const [ text, setText ] = useState( '' );
	const results = useSearch( search, text );

	return (
		<Modal
			title={ title }
			onRequestClose={ onClose }
			className="cwchoice-dialog cwchoice-picker"
			focusOnMount="firstContentElement"
		>
			<div className="cwchoice-picker__search">
				<label htmlFor={ id }>{ label }</label>
				<div className="cwchoice-picker__field">
					<input
						id={ id }
						type="search"
						value={ text }
						onChange={ ( event ) => setText( event.target.value ) }
					/>
					{ action?.( text ) }
				</div>
			</div>
			<ResultList results={ results }>{ children }</ResultList>
			<p className="cwchoice-picker__note" role="status">
				{ note }
			</p>
		</Modal>
	);
}
