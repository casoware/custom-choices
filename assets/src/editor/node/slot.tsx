import { __ } from '@wordpress/i18n';
import { fulfillmentLabels, linkLabels, perLabels } from '../labels';
import {
	type JsonObject,
	listAt,
	moveItem,
	numberAt,
	objectAt,
	textAt,
	withItem,
	withMembers,
} from '../model/json';
import { concreteId, productRef, productsOf } from '../model/nodes';
import { useAnchor } from '../parts/anchors';
import { MoveButtons, RemoveButton } from '../parts/buttons';
import { useCatalog } from '../parts/context';
import {
	Errors,
	IntegerField,
	MoneyField,
	PercentField,
	SelectField,
} from '../parts/fields';
import { type PartProps, setters } from '../parts/part';
import { ProductButton, ProductName } from '../parts/products';
import { AttributeFields } from './attributes';
import { PriceFields } from './price';

/**
 * What is special about a node that offers products.
 *
 * @param props
 * @param props.onRemoveProduct Takes one out, with everything that names it.
 * @param props.onSelectChange  When it takes one product or several.
 */
export function SlotSettings( {
	onRemoveProduct,
	onSelectChange,
	...part
}: PartProps & {
	onRemoveProduct: ( index: number ) => void;
	onSelectChange: ( node: JsonObject, isMultiple: boolean ) => void;
} ) {
	const { value, onChange, path } = part;
	const select = objectAt( value, 'select' );
	const units = objectAt( value, 'units' );
	const { chosen } = setters( part );
	const selectPath = `${ path }/select`;
	const unitsPath = `${ path }/units`;
	const { host, group } = perLabels();
	const { id, issues } = useAnchor( `${ path }/units` );
	const unit = ( key: string, label: string ) => (
		<IntegerField
			label={ label }
			path={ `${ unitsPath }/${ key }` }
			value={ numberAt( units, key ) }
			onChange={ ( next ) =>
				onChange(
					withMembers( value, {
						units: withMembers( units, { [ key ]: next } ),
					} ),
					`${ unitsPath }/${ key }`
				)
			}
		/>
	);

	return (
		<>
			<SlotProducts { ...part } onRemove={ onRemoveProduct } />
			<section className="cwchoice-section" aria-labelledby={ id }>
				<h3 id={ id } tabIndex={ -1 }>
					{ __( 'Number and units', 'casoware-custom-choices' ) }
				</h3>
				<div className="cwchoice-row">
					<IntegerField
						label={ __(
							'Fewest products',
							'casoware-custom-choices'
						) }
						tip={ __(
							'How many different products the shopper may choose.',
							'casoware-custom-choices'
						) }
						path={ `${ selectPath }/min` }
						value={ numberAt( select, 'min' ) }
						onChange={ ( min ) =>
							onChange(
								withMembers( value, {
									select: withMembers( select, { min } ),
								} ),
								`${ selectPath }/min`
							)
						}
					/>
					<IntegerField
						label={ __(
							'Most products',
							'casoware-custom-choices'
						) }
						path={ `${ selectPath }/max` }
						value={ numberAt( select, 'max' ) }
						onChange={ ( max ) =>
							onSelectChange(
								withMembers( value, {
									select: withMembers( select, { max } ),
								} ),
								( max ?? 1 ) > 1
							)
						}
					/>
				</div>
				<div className="cwchoice-row">
					{ unit(
						'min',
						__( 'Fewest units', 'casoware-custom-choices' )
					) }
					{ unit(
						'max',
						__( 'Most units', 'casoware-custom-choices' )
					) }
					{ unit(
						'step',
						__( 'In steps of', 'casoware-custom-choices' )
					) }
					{ unit(
						'default',
						__( 'Units at first', 'casoware-custom-choices' )
					) }
					<SelectField
						label={ __( 'Counted', 'casoware-custom-choices' ) }
						path={ `${ unitsPath }/per` }
						value={ textAt( units, 'per' ) }
						options={ { host: host ?? '', group: group ?? '' } }
						onChange={ ( per ) =>
							onChange( { ...value, units: { ...units, per } } )
						}
					/>
				</div>
				<Errors
					id={ `${ id }-errors` }
					messages={ issues.map( ( { message } ) => message ) }
				/>
			</section>
			<section
				className="cwchoice-section"
				aria-labelledby={ `${ id }-price` }
			>
				<h3 id={ `${ id }-price` }>
					{ __( 'Price and supply', 'casoware-custom-choices' ) }
				</h3>
				<PriceFields
					isAccessory
					value={ objectAt( value, 'price' ) }
					path={ `${ path }/price` }
					onChange={ ( price, typing ) =>
						onChange( { ...value, price }, typing )
					}
				/>
				<Incentive { ...part } />
				<div className="cwchoice-row">
					<SelectField
						label={ __( 'Supply', 'casoware-custom-choices' ) }
						path={ `${ path }/fulfillment` }
						value={ textAt( value, 'fulfillment' ) }
						options={ fulfillmentLabels() }
						onChange={ chosen( 'fulfillment' ) }
					/>
					<SelectField
						label={ __( 'In the cart', 'casoware-custom-choices' ) }
						tip={ __(
							'A product that belongs to the main product goes with it. An item of its own has its catalog price and no discount.',
							'casoware-custom-choices'
						) }
						path={ `${ path }/link` }
						value={ textAt( value, 'link' ) }
						options={ linkLabels() }
						onChange={ chosen( 'link' ) }
					/>
				</div>
			</section>
		</>
	);
}

function Incentive( { value, onChange, path }: PartProps ) {
	const incentive = objectAt( value, 'hostIncentive' );
	const at = `${ path }/hostIncentive`;
	const isAmount = 'amountOff' in incentive;
	let kind = isAmount ? 'amountOff' : 'percentOffBps';

	if ( value.hostIncentive === undefined ) {
		kind = '';
	}

	const write = ( key: string ) => ( next: number | undefined ) =>
		onChange(
			withMembers( value, {
				hostIncentive: withMembers( incentive, { [ key ]: next } ),
			} ),
			`${ at }/${ key }`
		);

	return (
		<div className="cwchoice-row">
			<SelectField
				label={ __(
					'Discount on the main product',
					'casoware-custom-choices'
				) }
				tip={ __(
					'Applies while one of these products is chosen.',
					'casoware-custom-choices'
				) }
				path={ at }
				value={ kind }
				empty={ __( 'None', 'casoware-custom-choices' ) }
				options={ {
					percentOffBps: __(
						'Percent off',
						'casoware-custom-choices'
					),
					amountOff: __( 'Amount off', 'casoware-custom-choices' ),
				} }
				onChange={ ( next ) =>
					onChange(
						withMembers( value, {
							hostIncentive:
								next === '' ? undefined : { [ next ]: 0 },
						} )
					)
				}
			/>
			{ kind === 'percentOffBps' && (
				<PercentField
					label={ __( 'Percent', 'casoware-custom-choices' ) }
					path={ `${ at }/percentOffBps` }
					value={ numberAt( incentive, 'percentOffBps' ) }
					onChange={ write( 'percentOffBps' ) }
				/>
			) }
			{ kind === 'amountOff' && (
				<MoneyField
					label={ __( 'Amount', 'casoware-custom-choices' ) }
					path={ `${ at }/amountOff` }
					value={ numberAt( incentive, 'amountOff' ) }
					onChange={ write( 'amountOff' ) }
				/>
			) }
		</div>
	);
}

/**
 * The products that a slot or box offers.
 *
 * @param props
 * @param props.value
 * @param props.onChange
 * @param props.path
 * @param props.onRemove Takes one out, with everything that names it.
 */
export function SlotProducts( {
	value,
	onChange,
	path,
	onRemove,
}: PartProps & { onRemove: ( index: number ) => void } ) {
	const catalog = useCatalog();
	const source = objectAt( value, 'source' );
	const all = listAt( source, 'products' );
	const products = productsOf( value );
	const at = `${ path }/source/products`;
	const { id, issues } = useAnchor( `${ path }/source` );
	const write = ( next: readonly JsonObject[ string ][] ) =>
		onChange( { ...value, source: { ...source, products: [ ...next ] } } );

	return (
		<section className="cwchoice-section" aria-labelledby={ id }>
			<h3 id={ id } tabIndex={ -1 }>
				{ __( 'Products to choose from', 'casoware-custom-choices' ) }
			</h3>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<ol className="cwchoice-products">
				{ products.map( ( product, index ) => {
					const name = catalog.productName( concreteId( product ) );
					return (
						<li key={ `${ concreteId( product ) }/${ index }` }>
							<div className="cwchoice-binding__head">
								<ProductName id={ concreteId( product ) } />
								<span className="cwchoice-binding__buttons">
									<MoveButtons
										name={ name }
										index={ index }
										count={ products.length }
										onMove={ ( to ) =>
											write( moveItem( all, index, to ) )
										}
									/>
									<RemoveButton
										name={ name }
										onClick={ () => onRemove( index ) }
									/>
								</span>
							</div>
							<AttributeFields
								value={ product }
								path={ `${ at }/${ index }` }
								onChange={ ( next ) =>
									write( withItem( all, index, next ) )
								}
							/>
						</li>
					);
				} ) }
			</ol>
			<ProductButton
				label={ __( 'Add products', 'casoware-custom-choices' ) }
				isPart
				staysOpen
				onPick={ ( choice ) =>
					write( [ ...all, productRef( choice ) ] )
				}
			/>
		</section>
	);
}
