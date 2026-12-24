import { __ } from '@wordpress/i18n';
import { fulfillmentLabels, perLabels } from '../labels';
import {
	type JsonObject,
	listAt,
	moveItem,
	numberAt,
	objectAt,
	objectsAt,
	textAt,
	withItem,
	withMembers,
} from '../model/json';
import { concreteId, newBinding, productRef } from '../model/nodes';
import { useAnchor } from '../parts/anchors';
import { Id, MoveButtons, RemoveButton } from '../parts/buttons';
import { useCatalog } from '../parts/context';
import { Errors, IntegerField, SelectField } from '../parts/fields';
import { type PartProps, setters } from '../parts/part';
import { ProductButton, ProductName } from '../parts/products';
import { AttributeFields } from './attributes';
import { PriceFields } from './price';

/**
 * The products that an answer adds.
 *
 * @param props
 * @param props.value
 * @param props.onChange
 * @param props.path
 * @param props.type       Of the node.
 * @param props.isRequired Whether an empty list is a mistake.
 */
export function Bindings( {
	value: owner,
	onChange,
	path,
	type,
	isRequired = false,
}: PartProps & { type: string; isRequired?: boolean } ) {
	const all = listAt( owner, 'bindings' );
	const bindings = objectsAt( owner, 'bindings' );
	const { id, issues } = useAnchor( `${ path }/bindings` );
	const write = ( next: readonly JsonObject[ string ][], typing?: string ) =>
		onChange(
			withMembers( owner, {
				bindings:
					next.length > 0 || isRequired ? [ ...next ] : undefined,
			} ),
			typing
		);

	return (
		<div className="cwchoice-bindings" id={ id } tabIndex={ -1 }>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			{ bindings.map( ( binding, index ) => (
				<Binding
					key={ `${ binding.role }/${ index }` }
					value={ binding }
					path={ `${ path }/bindings/${ index }` }
					type={ type }
					index={ index }
					count={ bindings.length }
					onChange={ ( next, typing ) =>
						write( withItem( all, index, next ), typing )
					}
					onMove={ ( to ) => write( moveItem( all, index, to ) ) }
					onRemove={ () =>
						write( withItem( all, index, undefined ) )
					}
				/>
			) ) }
			<ProductButton
				label={
					bindings.length > 0
						? __( 'Add another product', 'casoware-custom-choices' )
						: __(
								'Use existing product',
								'casoware-custom-choices'
							)
				}
				allowsParents={ false }
				onPick={ ( choice ) =>
					write( [ ...all, newBinding( choice, type ) ] )
				}
			/>
		</div>
	);
}

function Binding( {
	type,
	index,
	count,
	onMove,
	onRemove,
	...part
}: PartProps & {
	type: string;
	index: number;
	count: number;
	onMove: ( to: number ) => void;
	onRemove: () => void;
} ) {
	const { value, onChange, path } = part;
	const { id, issues } = useAnchor( path );
	const product = concreteId( value );
	const name = useCatalog().productName( product );
	const units = objectAt( value, 'units' );
	const { host, group, answer } = perLabels();

	return (
		<fieldset className="cwchoice-binding" id={ id } tabIndex={ -1 }>
			<legend className="screen-reader-text">{ name }</legend>
			<div className="cwchoice-binding__head">
				<ProductName id={ product } />
				<span className="cwchoice-binding__buttons">
					<ProductButton
						label={ __( 'Replace', 'casoware-custom-choices' ) }
						variant="tertiary"
						allowsParents={ false }
						onPick={ ( choice ) =>
							onChange(
								withMembers( value, {
									variationId: undefined,
									attributes: undefined,
									...productRef( choice ),
								} )
							)
						}
					/>
					<MoveButtons
						name={ name }
						index={ index }
						count={ count }
						onMove={ onMove }
					/>
					<RemoveButton name={ name } onClick={ onRemove } />
				</span>
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<AttributeFields { ...part } />
			<div className="cwchoice-row">
				<IntegerField
					label={ __( 'Units', 'casoware-custom-choices' ) }
					path={ `${ path }/units/count` }
					value={ numberAt( units, 'count' ) }
					onChange={ ( next ) =>
						onChange(
							withMembers( value, {
								units: withMembers( units, { count: next } ),
							} ),
							`${ path }/units/count`
						)
					}
				/>
				<SelectField
					label={ __( 'Counted', 'casoware-custom-choices' ) }
					path={ `${ path }/units/per` }
					value={ textAt( units, 'per' ) }
					options={ {
						host: host ?? '',
						group: group ?? '',
						...( type === 'number' || units.per === 'answer'
							? { answer: answer ?? '' }
							: {} ),
					} }
					onChange={ ( per ) =>
						onChange(
							withMembers( value, { units: { ...units, per } } )
						)
					}
				/>
				<SelectField
					label={ __( 'Supply', 'casoware-custom-choices' ) }
					path={ `${ path }/fulfillment` }
					value={ textAt( value, 'fulfillment' ) }
					options={ fulfillmentLabels() }
					onChange={ setters( part ).chosen( 'fulfillment' ) }
				/>
			</div>
			<PriceFields
				value={ objectAt( value, 'price' ) }
				path={ `${ path }/price` }
				allowsAnswer={ type === 'amount' }
				onChange={ ( price, typing ) =>
					onChange( { ...value, price }, typing )
				}
			/>
			<div className="cwchoice-binding__role">
				{ __( 'Role', 'casoware-custom-choices' ) }{ ' ' }
				<Id value={ textAt( value, 'role' ) } />
			</div>
		</fieldset>
	);
}
