import { Button } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { named } from '../labels';
import type { ProductChoice } from '../model/nodes';
import { choiceOf, type Product } from '../session/catalog';
import { productUrl, settings } from '../settings';
import { useCatalog } from './context';
import { CreateProduct } from './create';
import { Picker, ResultList, useSearch } from './picker';

const Facts = ( { product }: { product: Product } ) => (
	<span className="cwchoice-facts">
		<code>
			{ product.sku || __( 'no SKU', 'casoware-custom-choices' ) }
		</code>
		{ product.sku && ! product.isOwnSku && (
			<span>
				{ __( 'SKU of the product', 'casoware-custom-choices' ) }
			</span>
		) }
		{ product.attributes
			.filter( ( { isOpen } ) => isOpen )
			.map( ( { axis, name } ) => (
				<span key={ axis }>
					{ sprintf(
						/* translators: %s: name of an attribute that a variation leaves open, such as "Color". */
						__( 'any %s', 'casoware-custom-choices' ),
						name
					) }
				</span>
			) ) }
		{ ( product.price || product.type !== 'variable' ) && (
			<span>
				{ product.price?.text ??
					__( 'no price', 'casoware-custom-choices' ) }
			</span>
		) }
		{ stockText( product ) && <span>{ stockText( product ) }</span> }
		<span>#{ product.id }</span>
		{ product.isHidden && (
			<span>{ __( 'hidden', 'casoware-custom-choices' ) }</span>
		) }
		{ product.status !== 'publish' && (
			<span>{ __( 'not published', 'casoware-custom-choices' ) }</span>
		) }
	</span>
);

/**
 * Only what an author has to know. Empty when units are not counted and there are some.
 *
 * @param product
 * @param product.stock
 */
function stockText( { stock }: Product ): string {
	if ( stock.quantity !== null ) {
		return sprintf(
			/* translators: %d: number of units. */
			__( '%d in stock', 'casoware-custom-choices' ),
			stock.quantity
		);
	}

	return stock.status === 'outofstock'
		? __( 'out of stock', 'casoware-custom-choices' )
		: '';
}

/**
 * A product by ID: its name with a link, SKU and price.
 *
 * @param props
 * @param props.id Of a product or variation.
 */
export function ProductName( { id }: { id: number } ) {
	const product = useCatalog().product( id );

	if ( ! product ) {
		return (
			<span className="cwchoice-product">
				<span>#{ id }</span>
				{ product === null && (
					<strong className="cwchoice-errors">
						{ __(
							'This product does not exist.',
							'casoware-custom-choices'
						) }
					</strong>
				) }
			</span>
		);
	}

	return (
		<span className="cwchoice-product">
			<a
				href={ productUrl( product.parentId || product.id ) }
				target="_blank"
				rel="noreferrer"
			>
				{ product.name }
				<span className="screen-reader-text">
					{ __( '(opens in a new tab)', 'casoware-custom-choices' ) }
				</span>
			</a>
			<Facts product={ product } />
		</span>
	);
}

interface PickProps {
	onPick: ( choice: ProductChoice ) => void;
	/** Whether a product with variations can be chosen as a whole. */
	allowsParents?: boolean;
	/** Whether it is to be a part: the list says what does not fit, and a new product can be created. */
	isPart?: boolean;
}

interface ResultProps extends Omit< PickProps, 'onPick' > {
	onPick: ( product: Product ) => void;
}

function Result( {
	product,
	onPick,
	allowsParents = false,
	isPart = false,
}: ResultProps & { product: Product } ) {
	const [ isOpen, setOpen ] = useState( false );
	const isParent = product.type === 'variable';
	// Nothing in the place where it is offered can change that, unlike a missing price or SKU.
	const isRefused =
		isPart &&
		product.problems.some( ( { error } ) => error === 'required_choices' );
	const name = (
		<>
			<span className="cwchoice-picker__name">{ product.name }</span>
			<Facts product={ product } />
			{ isPart &&
				product.problems.map( ( { error, message } ) => (
					<span key={ error } className="cwchoice-picker__problem">
						{ message }
					</span>
				) ) }
		</>
	);

	return (
		<>
			<div className="cwchoice-picker__result">
				{ isParent && ! allowsParents ? (
					<div className="cwchoice-picker__parent">{ name }</div>
				) : (
					<button
						type="button"
						disabled={ isRefused }
						onClick={ () => onPick( product ) }
					>
						{ name }
					</button>
				) }
				{ isParent && (
					<Button
						size="compact"
						variant="tertiary"
						aria-expanded={ isOpen }
						onClick={ () => setOpen( ! isOpen ) }
					>
						{ __( 'Variations', 'casoware-custom-choices' ) }
					</Button>
				) }
			</div>
			{ isOpen && (
				<Variations
					parent={ product }
					onPick={ onPick }
					isPart={ isPart }
				/>
			) }
		</>
	);
}

function Variations( {
	parent,
	...result
}: ResultProps & { parent: Product } ) {
	const catalog = useCatalog();
	const search = useCallback(
		( _: string, page: number, signal: AbortSignal ) =>
			catalog.variations( parent, page, signal ),
		[ catalog, parent ]
	);

	return (
		<div className="cwchoice-picker__variations">
			<ResultList results={ useSearch( search, '' ) }>
				{ ( product ) => <Result { ...result } product={ product } /> }
			</ResultList>
		</div>
	);
}

/**
 * A button that opens the search for a product.
 *
 * @param props
 * @param props.label         Of the button.
 * @param props.title
 * @param props.onPick
 * @param props.allowsParents
 * @param props.isPart
 * @param props.staysOpen     To choose several.
 * @param props.variant       Look of the button.
 */
export function ProductButton( {
	label,
	title = label,
	onPick,
	staysOpen = false,
	variant = 'secondary',
	...result
}: PickProps & {
	label: string;
	/** Of the dialog, and the name of the button when it says more than the label. */
	title?: string;
	staysOpen?: boolean;
	variant?: 'secondary' | 'tertiary';
} ) {
	const [ isOpen, setOpen ] = useState( false );
	/** Name of the product that is about to be created, null while the list is shown. */
	const [ created, setCreated ] = useState< string | null >( null );
	const catalog = useCatalog();
	const [ note, setNote ] = useState( '' );
	const pick = ( product: Product ) => {
		onPick( choiceOf( product ) );
		setNote(
			named( __( 'Added', 'casoware-custom-choices' ), product.name )
		);
		setCreated( null );
		setOpen( staysOpen );
	};

	return (
		<>
			<Button
				variant={ variant }
				size="compact"
				aria-label={
					title === label ? undefined : named( title, label )
				}
				onClick={ () => setOpen( true ) }
			>
				{ label }
			</Button>
			{ isOpen && created !== null && (
				<CreateProduct
					name={ created }
					onCreate={ pick }
					onClose={ () => setCreated( null ) }
				/>
			) }
			{ isOpen && created === null && (
				<Picker
					title={ title }
					label={ __( 'Name, SKU or ID', 'casoware-custom-choices' ) }
					search={ catalog.search }
					note={ note }
					onClose={ () => {
						setOpen( false );
						setNote( '' );
					} }
					action={
						result.isPart && settings.canCreate
							? ( text ) => (
									<Button
										variant="secondary"
										size="compact"
										onClick={ () =>
											setCreated( text.trim() )
										}
									>
										{ __(
											'Create a product…',
											'casoware-custom-choices'
										) }
									</Button>
								)
							: undefined
					}
				>
					{ ( product ) => (
						<Result
							{ ...result }
							product={ product }
							onPick={ pick }
						/>
					) }
				</Picker>
			) }
		</>
	);
}
