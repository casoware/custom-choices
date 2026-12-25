import { __ } from '@wordpress/i18n';
import { fulfillmentLabels } from '../labels';
import { numberAt, objectAt, textAt, withMembers } from '../model/json';
import { PriceFields } from '../node/price';
import { SlotProducts } from '../node/slot';
import { useAnchor } from '../parts/anchors';
import { Errors, IntegerField, SelectField } from '../parts/fields';
import { type PartProps, setters } from '../parts/part';

/**
 * What is special about a box that the shopper fills: what goes in, and how many items make it full.
 *
 * @param props
 * @param props.onRemoveProduct Takes one out, with everything that names it.
 */
export function BoxSettings( {
	onRemoveProduct,
	...part
}: PartProps & { onRemoveProduct: ( index: number ) => void } ) {
	const { value, onChange, path } = part;
	const { chosen } = setters( part );
	const fill = objectAt( value, 'fill' );
	const fillPath = `${ path }/fill`;
	const { id, issues } = useAnchor( fillPath );
	const items = ( key: 'min' | 'max', label: string ) => (
		<IntegerField
			label={ label }
			path={ `${ fillPath }/${ key }` }
			value={ numberAt( fill, key ) }
			onChange={ ( next ) =>
				onChange(
					withMembers( value, {
						fill: withMembers( fill, { [ key ]: next } ),
					} ),
					`${ fillPath }/${ key }`
				)
			}
		/>
	);

	return (
		<>
			<SlotProducts { ...part } onRemove={ onRemoveProduct } />
			<section className="cwchoice-section" aria-labelledby={ id }>
				<h3 id={ id } tabIndex={ -1 }>
					{ __( 'Items in one box', 'casoware-custom-choices' ) }
				</h3>
				<div className="cwchoice-row">
					{ items(
						'min',
						__( 'At least', 'casoware-custom-choices' )
					) }
					{ items(
						'max',
						__( 'At most', 'casoware-custom-choices' )
					) }
				</div>
				<p>
					{ __(
						'All products together. The same number twice is a box that has to be full.',
						'casoware-custom-choices'
					) }
				</p>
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
				<div className="cwchoice-row">
					<SelectField
						label={ __( 'Supply', 'casoware-custom-choices' ) }
						path={ `${ path }/fulfillment` }
						value={ textAt( value, 'fulfillment' ) }
						options={ fulfillmentLabels() }
						onChange={ chosen( 'fulfillment' ) }
					/>
				</div>
			</section>
		</>
	);
}
