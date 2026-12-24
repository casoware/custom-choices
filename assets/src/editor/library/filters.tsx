import { Button } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { named, statusLabels } from '../labels';
import type { ListAnswer, Status } from '../session/api';
import type { Term, TermKind } from '../session/catalog';
import { pageUrl } from '../settings';
import { useCatalog, useOnChange } from '../parts/context';
import { TextField } from '../parts/fields';
import { Picker } from '../parts/picker';
import { ProductButton } from '../parts/products';
import { addressOf, isFiltered, type Query } from './query';

interface FilterProps {
	query: Query;
	onChange: ( change: Partial< Query > ) => void;
}

const STATUSES: Status[] = [ 'published', 'draft', 'paused', 'trashed' ];

/**
 * The statuses with their numbers, as in the lists of WordPress.
 *
 * @param props
 * @param props.query
 * @param props.counts   Null before the first answer.
 * @param props.onChange
 */
export function StatusLinks( {
	query,
	counts,
	onChange,
}: FilterProps & { counts: ListAnswer[ 'counts' ] | null } ) {
	const labels = statusLabels();
	const all = counts
		? counts.published + counts.draft + counts.paused
		: undefined;
	const items: [ Query[ 'status' ], string, number | undefined ][] = [
		[ '', __( 'All', 'casoware-custom-choices' ), all ],
		...STATUSES.map( ( status ): [ Status, string, number | undefined ] => [
			status,
			labels[ status ],
			counts?.[ status ],
		] ),
	];

	return (
		<ul className="subsubsub">
			{ items
				.filter(
					( [ status, , count ] ) =>
						count !== 0 || status === '' || status === query.status
				)
				.map( ( [ status, label, count ], index ) => (
					<li key={ status }>
						{ index > 0 && ' | ' }
						<a
							href={ pageUrl(
								addressOf( { ...query, status, page: 1 } )
							) }
							className={
								status === query.status ? 'current' : ''
							}
							aria-current={
								status === query.status ? 'page' : undefined
							}
							onClick={ ( event ) => {
								if ( ! event.ctrlKey && ! event.metaKey ) {
									event.preventDefault();
									onChange( { status } );
								}
							} }
						>
							{ label }{ ' ' }
							{ count !== undefined && (
								<span className="count">({ count })</span>
							) }
						</a>
					</li>
				) ) }
		</ul>
	);
}

/**
 * Everything that the list can be searched for.
 *
 * @param props
 * @param props.query
 * @param props.onChange
 */
export function Filters( { query, onChange }: FilterProps ) {
	const [ texts, setTexts ] = useState( {
		search: query.search,
		sku: query.sku,
		field: query.field,
	} );
	const text = ( name: keyof typeof texts, label: string, tip?: string ) => (
		<TextField
			label={ label }
			tip={ tip }
			value={ texts[ name ] }
			onChange={ ( value ) => setTexts( { ...texts, [ name ]: value } ) }
		/>
	);

	// The list follows the typing after a moment.
	useOnChange( JSON.stringify( texts ), () => {
		const timer = setTimeout( () => {
			if (
				texts.search !== query.search ||
				texts.sku !== query.sku ||
				texts.field !== query.field
			) {
				onChange( texts );
			}
		}, 300 );
		return () => clearTimeout( timer );
	} );

	return (
		<search className="cwchoice-filters">
			{ text( 'search', __( 'Title or ID', 'casoware-custom-choices' ) ) }
			{ text(
				'field',
				__( 'Label of a choice', 'casoware-custom-choices' )
			) }
			{ text(
				'sku',
				__( 'SKU', 'casoware-custom-choices' ),
				__(
					'The exact SKU of a product with choices or of a product that choices add.',
					'casoware-custom-choices'
				)
			) }
			<ProductFilter
				label={ __( 'Applies to', 'casoware-custom-choices' ) }
				id={ query.product }
				onChange={ ( product ) => onChange( { product } ) }
			/>
			<ProductFilter
				label={ __( 'Offers', 'casoware-custom-choices' ) }
				id={ query.component }
				onChange={ ( component ) => onChange( { component } ) }
			/>
			<TermFilter
				kind="category"
				label={ __( 'Category', 'casoware-custom-choices' ) }
				id={ query.category }
				onChange={ ( category ) => onChange( { category } ) }
			/>
			<TermFilter
				kind="tag"
				label={ __( 'Tag', 'casoware-custom-choices' ) }
				id={ query.tag }
				onChange={ ( tag ) => onChange( { tag } ) }
			/>
			{ isFiltered( query ) && (
				<Button
					variant="link"
					onClick={ () => {
						const empty = { search: '', sku: '', field: '' };
						setTexts( empty );
						onChange( {
							...empty,
							product: 0,
							component: 0,
							category: 0,
							tag: 0,
						} );
					} }
				>
					{ __( 'Clear the filters', 'casoware-custom-choices' ) }
				</Button>
			) }
		</search>
	);
}

const Chosen = ( {
	label,
	name,
	onClear,
}: {
	label: string;
	name: string;
	onClear: () => void;
} ) => (
	<span className="cwchoice-chip">
		{ name }
		<Button
			icon="no-alt"
			size="small"
			label={ sprintf(
				/* translators: %s: name of a filter. */
				__( 'Remove the filter “%s”', 'casoware-custom-choices' ),
				label
			) }
			onClick={ onClear }
		/>
	</span>
);

interface IdFilterProps {
	label: string;
	id: number;
	onChange: ( id: number ) => void;
}

function ProductFilter( { label, id, onChange }: IdFilterProps ) {
	const catalog = useCatalog();

	return (
		<div className="cwchoice-control">
			<div className="cwchoice-control__label">{ label }</div>
			{ id > 0 ? (
				<Chosen
					label={ label }
					name={ catalog.productName( id ) }
					onClear={ () => onChange( 0 ) }
				/>
			) : (
				<ProductButton
					label={ __( 'Product…', 'casoware-custom-choices' ) }
					title={ label }
					allowsParents
					onPick={ ( { productId, variationId } ) =>
						onChange( variationId ?? productId )
					}
				/>
			) }
		</div>
	);
}

function TermFilter( {
	kind,
	label,
	id,
	onChange,
}: IdFilterProps & { kind: TermKind } ) {
	const catalog = useCatalog();
	const [ isOpen, setOpen ] = useState( false );
	const search = useCallback(
		( text: string, page: number, signal: AbortSignal ) =>
			catalog.searchTerms( kind, text, page, signal ),
		[ catalog, kind ]
	);

	return (
		<div className="cwchoice-control">
			<div className="cwchoice-control__label">{ label }</div>
			{ id > 0 ? (
				<Chosen
					label={ label }
					name={ catalog.targetName( kind, id ) }
					onClear={ () => onChange( 0 ) }
				/>
			) : (
				<Button
					variant="secondary"
					size="compact"
					aria-label={ named(
						label,
						__( 'Choose', 'casoware-custom-choices' )
					) }
					onClick={ () => setOpen( true ) }
				>
					{ __( 'Choose', 'casoware-custom-choices' ) }
				</Button>
			) }
			{ isOpen && (
				<Picker< Term >
					title={ label }
					label={ __( 'Name', 'casoware-custom-choices' ) }
					search={ search }
					onClose={ () => setOpen( false ) }
				>
					{ ( term ) => (
						<div className="cwchoice-picker__result">
							<button
								type="button"
								onClick={ () => {
									setOpen( false );
									onChange( term.id );
								} }
							>
								<span className="cwchoice-picker__name">
									{ term.name }
								</span>
								<span className="cwchoice-facts">
									<code>{ term.slug }</code>
								</span>
							</button>
						</div>
					) }
				</Picker>
			) }
		</div>
	);
}
