import { Button, Notice, Spinner } from '@wordpress/components';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { named, presetLabels, statusLabels, templateLabels } from '../labels';
import {
	type Change,
	changeStatus,
	cloneDefinition,
	type Definition,
	type DefinitionHead,
	type ListAnswer,
	listDefinitions,
	type ListItem,
	readDefinition,
} from '../session/api';
import { carryOut } from '../session/carry-out';
import { ApiError } from '../session/error';
import { readContent } from '../session/session';
import { pageUrl, settings } from '../settings';
import { useOnChange } from '../parts/context';
import { Id } from '../parts/buttons';
import { ChangeDialog } from '../screen/change-dialog';
import { copyTitle } from '../screen/copy-title';
import { dateText } from '../screen/dates';
import { exportFile } from '../screen/export-file';
import { Revisions } from '../screen/revisions';
import { useAnnouncer } from '../screen/announcer';
import { Filters, StatusLinks } from './filters';
import { addressOf, isFiltered, partsOf, type Query, readQuery } from './query';

const now = < T, >( task: () => Promise< T > ) => task();

interface Asked {
	definition: DefinitionHead;
	change: Change;
	revision?: number;
}

/** Every definition of the shop, and what can be done with it. */
export function Library() {
	const [ query, setQuery ] = useState< Query >( () =>
		readQuery( window.location.search )
	);
	const [ answer, setAnswer ] = useState< ListAnswer | null >( null );
	const [ round, setRound ] = useState( 0 );
	const [ isBusy, setBusy ] = useState( true );
	const [ said, setSaid ] = useState< {
		text: string;
		isError: boolean;
	} | null >( null );
	const [ asked, setAsked ] = useState< Asked | null >( null );
	const [ history, setHistory ] = useState< Definition | null >( null );
	const [ announce, announcer ] = useAnnouncer();
	const heading = useRef< HTMLHeadingElement >( null );
	const address = addressOf( query );

	useOnChange( `${ JSON.stringify( address ) } ${ round }`, () => {
		window.history.replaceState( null, '', pageUrl( address ) );
		const abort = new AbortController();
		setBusy( true );
		listDefinitions( partsOf( query ), abort.signal )
			.then( ( next ) => {
				if ( abort.signal.aborted ) {
					return;
				}

				// The last one of a page can be gone.
				if ( next.items.length === 0 && query.page > 1 ) {
					setQuery( { ...query, page: Math.max( 1, next.pages ) } );
					return;
				}

				setAnswer( next );
				setBusy( false );
			} )
			.catch( ( error: unknown ) => {
				if ( ! abort.signal.aborted ) {
					fail( error );
					setBusy( false );
				}
			} );
		return () => abort.abort();
	} );

	const change = ( next: Partial< Query > ) =>
		setQuery( ( present ) => ( { ...present, page: 1, ...next } ) );
	const say = ( text: string ) => {
		setSaid( { text, isError: false } );
		announce( text );
		setRound( ( present ) => present + 1 );
		heading.current?.focus();
	};
	const fail = ( error: unknown ) => {
		const text = error instanceof ApiError ? error.message : '';
		setSaid( { text, isError: true } );
		announce( text );
	};
	const isEmpty =
		answer !== null &&
		answer.total === 0 &&
		! isFiltered( query ) &&
		Object.values( answer.counts ).every( ( count ) => count === 0 );

	return (
		<>
			<h1 className="wp-heading-inline" ref={ heading } tabIndex={ -1 }>
				{ __( 'Custom Choices', 'casoware-custom-choices' ) }
			</h1>
			{ ! isEmpty &&
				settings.templates.map( ( template ) => (
					<a
						key={ template }
						className="page-title-action"
						href={ pageUrl( { template } ) }
					>
						{ templateLabels()[ template ] }
					</a>
				) ) }
			{ ! isEmpty && (
				<a className="page-title-action" href={ settings.importUrl }>
					{ __( 'Import dropdowns', 'casoware-custom-choices' ) }
				</a>
			) }
			{ settings.pickListUrl && (
				<a className="page-title-action" href={ settings.pickListUrl }>
					{ __( 'Pick lists', 'casoware-custom-choices' ) }
				</a>
			) }
			<a className="page-title-action" href={ settings.settingsUrl }>
				{ __( 'Settings', 'casoware-custom-choices' ) }
			</a>
			<hr className="wp-header-end" />
			{ said && (
				<Notice
					status={ said.isError ? 'error' : 'success' }
					onRemove={ () => setSaid( null ) }
				>
					{ said.text }
				</Notice>
			) }
			{ isEmpty ? (
				<Empty />
			) : (
				<>
					<StatusLinks
						query={ query }
						counts={ answer?.counts ?? null }
						onChange={ change }
					/>
					<Filters query={ query } onChange={ change } />
					<Table
						answer={ answer }
						isBusy={ isBusy }
						query={ query }
						onChange={ change }
						actions={ ( item ) => (
							<Actions
								item={ item }
								onAsk={ ( next ) =>
									setAsked( {
										definition: item,
										change: next,
									} )
								}
								onHistory={ setHistory }
								onDone={ say }
								onError={ fail }
							/>
						) }
					/>
				</>
			) }
			{ asked && (
				<ChangeDialog
					definition={ asked.definition }
					change={ asked.change }
					{ ...( asked.revision === undefined
						? {}
						: { revision: asked.revision } ) }
					ask={ now }
					onConfirm={ ( waiting ) =>
						carryOut(
							asked.definition,
							asked.change,
							asked.revision ?? 0,
							waiting
						)
					}
					onDone={ ( { title, key, status } ) =>
						say(
							`${ title || key }: ${ statusLabels()[ status ] }`
						)
					}
					onClose={ () => setAsked( null ) }
				/>
			) }
			{ history && (
				<Revisions
					definition={ history }
					draft={
						readContent( history.title, history.document )
							?.document ?? null
					}
					onRollback={ ( revision ) => {
						setHistory( null );
						setAsked( {
							definition: history,
							change: 'rollback',
							revision,
						} );
					} }
					onClose={ () => setHistory( null ) }
				/>
			) }
			{ announcer }
		</>
	);
}

/** What a shop without definitions sees. */
const Empty = () => (
	<div className="cwchoice-empty">
		<h2>
			{ __( 'What should shoppers choose?', 'casoware-custom-choices' ) }
		</h2>
		<div className="cwchoice-empty__cards">
			<a href={ pageUrl( { template: 'fields' } ) }>
				<strong>{ __( 'Fields', 'casoware-custom-choices' ) }</strong>
				<span>
					{ __(
						'Questions about the product, such as a length, a color or a text to print. An answer can add a product with its own SKU and price.',
						'casoware-custom-choices'
					) }
				</span>
			</a>
			<a href={ pageUrl( { template: 'accessories' } ) }>
				<strong>
					{ __( 'Accessories', 'casoware-custom-choices' ) }
				</strong>
				<span>
					{ __(
						'Products to buy with it, at a price of their own, such as an adapter with 10% off.',
						'casoware-custom-choices'
					) }
				</span>
			</a>
			<a href={ pageUrl( { template: 'kit' } ) }>
				<strong>{ __( 'Kit', 'casoware-custom-choices' ) }</strong>
				<span>
					{ __(
						'A product made of parts that have stock of their own, such as a kit with a left and a right end.',
						'casoware-custom-choices'
					) }
				</span>
			</a>
			<a href={ pageUrl( { template: 'box' } ) }>
				<strong>{ __( 'Box', 'casoware-custom-choices' ) }</strong>
				<span>
					{ __(
						'The shopper fills a box with a number of items, such as any six of ten kinds.',
						'casoware-custom-choices'
					) }
				</span>
			</a>
		</div>
		<p>
			<a href={ settings.importUrl }>
				{ __(
					'Import dropdowns that products have from another plugin',
					'casoware-custom-choices'
				) }
			</a>
		</p>
	</div>
);

function Table( {
	answer,
	isBusy,
	query,
	onChange,
	actions,
}: {
	answer: ListAnswer | null;
	isBusy: boolean;
	query: Query;
	onChange: ( change: Partial< Query > ) => void;
	actions: ( item: ListItem ) => ReactNode;
} ) {
	const sorted = ( orderby: Query[ 'orderby' ], label: string ) => {
		const isOn = query.orderby === orderby;
		const next = isOn && query.order === 'asc' ? 'desc' : 'asc';
		const direction = query.order === 'asc' ? 'ascending' : 'descending';

		return (
			<th scope="col" aria-sort={ isOn ? direction : 'none' }>
				<button
					type="button"
					className="button-link cwchoice-sort"
					onClick={ () => onChange( { orderby, order: next } ) }
				>
					{ label }
					<span
						aria-hidden="true"
						className={ `dashicons dashicons-arrow-${
							isOn && query.order === 'asc' ? 'up' : 'down'
						}${ isOn ? '' : ' is-off' }` }
					/>
				</button>
			</th>
		);
	};

	if ( ! answer ) {
		return isBusy ? <Spinner /> : null;
	}

	return (
		<div aria-busy={ isBusy }>
			<table className="wp-list-table widefat striped cwchoice-library">
				<caption className="screen-reader-text">
					{ __( 'Definitions', 'casoware-custom-choices' ) }
				</caption>
				<thead>
					<tr>
						{ sorted(
							'title',
							__( 'Title', 'casoware-custom-choices' )
						) }
						<th scope="col">
							{ __( 'Status', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">
							{ __( 'Applies to', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">
							{ __( 'Products', 'casoware-custom-choices' ) }
						</th>
						{ sorted(
							'priority',
							__( 'Priority', 'casoware-custom-choices' )
						) }
						<th scope="col">
							{ __( 'Owner', 'casoware-custom-choices' ) }
						</th>
						{ sorted(
							'updated',
							__( 'Last change', 'casoware-custom-choices' )
						) }
					</tr>
				</thead>
				<tbody>
					{ answer.items.map( ( item ) => (
						<Row
							key={ item.key }
							item={ item }
							actions={ actions( item ) }
						/>
					) ) }
				</tbody>
			</table>
			{ answer.items.length === 0 && (
				<p className="cwchoice-none">
					{ __( 'Nothing found.', 'casoware-custom-choices' ) }
				</p>
			) }
			<Pages
				answer={ answer }
				page={ query.page }
				onChange={ onChange }
			/>
		</div>
	);
}

/** So many targets are named in the list. */
const MOST_TARGETS = 3;

function Row( { item, actions }: { item: ListItem; actions: ReactNode } ) {
	const {
		key,
		title,
		status,
		publishedRevision,
		hasChanges,
		damaged,
		preset,
		priority,
		targets,
		exclusions,
		attachments,
		owner,
		updatedAt,
		lastChangeBy,
	} = item;
	const name = title || __( '(no title)', 'casoware-custom-choices' );
	const column = ( label: string ) => ( { 'data-colname': label } );

	return (
		<tr>
			<th scope="row">
				<strong>
					{ status === 'trashed' ? (
						name
					) : (
						<a href={ pageUrl( { definition: key } ) }>{ name }</a>
					) }
				</strong>
				<Id value={ key } />
				{ actions }
			</th>
			<td { ...column( __( 'Status', 'casoware-custom-choices' ) ) }>
				<span className={ `cwchoice-badge is-${ status }` }>
					{ statusLabels()[ status ] }
				</span>
				<div>
					{ [
						publishedRevision !== null &&
							sprintf(
								/* translators: %d: number of a revision. */
								__( 'Revision %d', 'casoware-custom-choices' ),
								publishedRevision
							),
						publishedRevision !== null &&
							hasChanges &&
							__( 'draft differs', 'casoware-custom-choices' ),
					]
						.filter( Boolean )
						.join( ', ' ) }
				</div>
				{ damaged.length > 0 && (
					<strong className="cwchoice-errors">
						{ damaged.includes( 'published' )
							? __(
									'The published revision is damaged. Its products cannot be bought.',
									'casoware-custom-choices'
								)
							: __(
									'The draft cannot be read.',
									'casoware-custom-choices'
								) }
					</strong>
				) }
			</td>
			<td { ...column( __( 'Applies to', 'casoware-custom-choices' ) ) }>
				{ presetLabels()[ preset ] && (
					<div className="cwchoice-muted">
						{ presetLabels()[ preset ] }
					</div>
				) }
				{ targets.slice( 0, MOST_TARGETS ).map( ( target, index ) => (
					<div key={ index }>{ target.name }</div>
				) ) }
				{ targets.length > MOST_TARGETS && (
					<div>
						{ sprintf(
							/* translators: %d: number of further products in a list. */
							_n(
								'and %d more',
								'and %d more',
								targets.length - MOST_TARGETS,
								'casoware-custom-choices'
							),
							targets.length - MOST_TARGETS
						) }
					</div>
				) }
				{ targets.length === 0 && '—' }
				{ exclusions > 0 && (
					<div>
						{ sprintf(
							/* translators: %d: number of exclusions. */
							_n(
								'with %d exclusion',
								'with %d exclusions',
								exclusions,
								'casoware-custom-choices'
							),
							exclusions
						) }
					</div>
				) }
			</td>
			<td { ...column( __( 'Products', 'casoware-custom-choices' ) ) }>
				{ attachments.count }
				{ attachments.more && '+' }
			</td>
			<td { ...column( __( 'Priority', 'casoware-custom-choices' ) ) }>
				{ priority }
			</td>
			<td { ...column( __( 'Owner', 'casoware-custom-choices' ) ) }>
				{ owner.name || '—' }
			</td>
			<td { ...column( __( 'Last change', 'casoware-custom-choices' ) ) }>
				{ dateText( updatedAt ) }
				<div className="cwchoice-muted">
					{ lastChangeBy ||
						__( 'unknown', 'casoware-custom-choices' ) }
				</div>
			</td>
		</tr>
	);
}

const Pages = ( {
	answer: { total, pages },
	page,
	onChange,
}: {
	answer: ListAnswer;
	page: number;
	onChange: ( change: Partial< Query > ) => void;
} ) => (
	<div className="cwchoice-pages">
		<span>
			{ sprintf(
				/* translators: %d: number of definitions. */
				_n(
					'%d definition',
					'%d definitions',
					total,
					'casoware-custom-choices'
				),
				total
			) }
		</span>
		{ pages > 1 && (
			<>
				<Button
					icon="arrow-left-alt2"
					size="compact"
					label={ __( 'Previous page', 'casoware-custom-choices' ) }
					disabled={ page <= 1 }
					accessibleWhenDisabled
					onClick={ () => onChange( { page: page - 1 } ) }
				/>
				<span>
					{ sprintf(
						/* translators: 1: page, 2: number of pages. */
						__( '%1$d of %2$d', 'casoware-custom-choices' ),
						page,
						pages
					) }
				</span>
				<Button
					icon="arrow-right-alt2"
					size="compact"
					label={ __( 'Next page', 'casoware-custom-choices' ) }
					disabled={ page >= pages }
					accessibleWhenDisabled
					onClick={ () => onChange( { page: page + 1 } ) }
				/>
			</>
		) }
	</div>
);

function Actions( {
	item,
	onAsk,
	onHistory,
	onDone,
	onError,
}: {
	item: ListItem;
	onAsk: ( change: Change ) => void;
	onHistory: ( definition: Definition ) => void;
	onDone: ( text: string ) => void;
	onError: ( error: unknown ) => void;
} ) {
	const { key, title, status, can, lockVersion } = item;
	const [ isBusy, setBusy ] = useState( false );
	const isThere = useRef( true );

	useEffect( () => {
		isThere.current = true;
		return () => {
			isThere.current = false;
		};
	}, [] );

	const run = async ( task: () => Promise< unknown > ) => {
		setBusy( true );

		try {
			await task();
		} catch ( error ) {
			onError( error );
		}

		if ( isThere.current ) {
			setBusy( false );
		}
	};
	const action = ( label: string, act: () => void, warns = false ) => (
		<button
			key={ label }
			type="button"
			className={ `button-link${ warns ? ' button-link-delete' : '' }` }
			aria-label={ named( label, title || key ) }
			disabled={ isBusy }
			onClick={ act }
		>
			{ label }
		</button>
	);

	return (
		<div className="cwchoice-actions">
			{ status !== 'trashed' && (
				<a
					href={ pageUrl( { definition: key } ) }
					aria-label={ named(
						__( 'Edit', 'casoware-custom-choices' ),
						title || key
					) }
				>
					{ __( 'Edit', 'casoware-custom-choices' ) }
				</a>
			) }
			{ status !== 'trashed' &&
				action(
					__( 'Clone', 'casoware-custom-choices' ),
					() =>
						void run( async () => {
							const copy = await cloneDefinition(
								key,
								copyTitle( title )
							);
							onDone(
								sprintf(
									/* translators: %s: title of a definition. */
									__(
										'“%s” is added as a draft.',
										'casoware-custom-choices'
									),
									copy.title
								)
							);
						} )
				) }
			{ can.pause &&
				action( __( 'Pause', 'casoware-custom-choices' ), () =>
					onAsk( 'pause' )
				) }
			{ can.resume &&
				action( __( 'Resume', 'casoware-custom-choices' ), () =>
					onAsk( 'resume' )
				) }
			{ action(
				__( 'Revisions', 'casoware-custom-choices' ),
				() =>
					void run( async () =>
						onHistory( await readDefinition( key ) )
					)
			) }
			{ action(
				__( 'Export', 'casoware-custom-choices' ),
				() =>
					void run( async () =>
						exportFile(
							key,
							( await readDefinition( key ) ).document
						)
					)
			) }
			{ can.trash &&
				action(
					__( 'Trash', 'casoware-custom-choices' ),
					() => onAsk( 'trash' ),
					true
				) }
			{ can.restore &&
				action(
					__( 'Restore', 'casoware-custom-choices' ),
					() =>
						void run( async () => {
							const restored = await changeStatus(
								key,
								'restored',
								lockVersion
							);
							onDone(
								`${ restored.title || key }: ${
									statusLabels()[ restored.status ]
								}`
							);
						} )
				) }
		</div>
	);
}
