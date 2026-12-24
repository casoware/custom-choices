import { Button } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { named } from '../labels';
import { storedPrice } from '../model/amounts';
import type { ProductChoice } from '../model/nodes';
import type { Product } from '../session/catalog';
import { moneyFormat, productUrl } from '../settings';
import { useCatalog } from './context';
import { Picker, ResultList, useSearch } from './picker';

const choiceOf = ( product: Product ): ProductChoice =>
	product.parentId > 0
		? {
				productId: product.parentId,
				variationId: product.id,
				isVirtual: product.isVirtual,
			}
		: { productId: product.id, isVirtual: product.isVirtual };

const Facts = ( { product }: { product: Product } ) => (
	<span className="cwchoice-facts">
		<code>
			{ product.sku || __( 'no SKU', 'casoware-custom-choices' ) }
		</code>
		<span>
			{ storedPrice( product.price, moneyFormat ) ||
				__( 'no price', 'casoware-custom-choices' ) }
		</span>
		<span>#{ product.id }</span>
		{ product.isHidden && (
			<span>{ __( 'hidden', 'casoware-custom-choices' ) }</span>
		) }
	</span>
);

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
	onPick: ( choice: ProductChoice, product: Product ) => void;
	/** Whether a product with variations can be chosen as a whole. */
	allowsParents: boolean;
}

function Result( {
	product,
	onPick,
	allowsParents,
}: PickProps & { product: Product } ) {
	const [ isOpen, setOpen ] = useState( false );
	const isParent = product.type === 'variable';
	const name = (
		<>
			<span className="cwchoice-picker__name">{ product.name }</span>
			<Facts product={ product } />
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
						onClick={ () => onPick( choiceOf( product ), product ) }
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
			{ isOpen && <Variations parent={ product } onPick={ onPick } /> }
		</>
	);
}

function Variations( {
	parent,
	onPick,
}: Pick< PickProps, 'onPick' > & { parent: Product } ) {
	const catalog = useCatalog();
	const search = useCallback(
		( _: string, page: number, signal: AbortSignal ) =>
			catalog.variations( parent, page, signal ),
		[ catalog, parent ]
	);

	return (
		<div className="cwchoice-picker__variations">
			<ResultList results={ useSearch( search, '' ) }>
				{ ( product ) => (
					<Result
						product={ product }
						onPick={ onPick }
						allowsParents={ false }
					/>
				) }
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
 * @param props.staysOpen     To choose several.
 * @param props.variant       Look of the button.
 */
export function ProductButton( {
	label,
	title = label,
	onPick,
	allowsParents,
	staysOpen = false,
	variant = 'secondary',
}: PickProps & {
	label: string;
	/** Of the dialog, and the name of the button when it says more than the label. */
	title?: string;
	staysOpen?: boolean;
	variant?: 'secondary' | 'tertiary';
} ) {
	const [ isOpen, setOpen ] = useState( false );
	const catalog = useCatalog();
	const [ picked, setPicked ] = useState( '' );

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
			{ isOpen && (
				<Picker
					title={ title }
					label={ __( 'Name, SKU or ID', 'casoware-custom-choices' ) }
					search={ catalog.search }
					onClose={ () => {
						setOpen( false );
						setPicked( '' );
					} }
				>
					{ ( product ) => (
						<Result
							product={ product }
							allowsParents={ allowsParents }
							onPick={ ( choice, chosen ) => {
								onPick( choice, chosen );
								setPicked( chosen.name );
								setOpen( staysOpen );
							} }
						/>
					) }
				</Picker>
			) }
			<span className="screen-reader-text" role="status">
				{ isOpen && picked
					? named( __( 'Added', 'casoware-custom-choices' ), picked )
					: '' }
			</span>
		</>
	);
}
