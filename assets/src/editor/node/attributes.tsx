import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { isObject, objectAt, textAt, withMembers } from '../model/json';
import { openAttributes, type ProductAttribute } from '../session/attributes';
import { useCatalog, useOnChange } from '../parts/context';
import { SelectField } from '../parts/fields';
import type { PartProps } from '../parts/part';

const ASK = '\u0000ask';

/**
 * The values of an attribute as a definition stores them, with their names.
 *
 * @param attribute Of the variable product.
 */
export function useValues(
	attribute: ProductAttribute
): Record< string, string > {
	const catalog = useCatalog();
	const [ values, setValues ] = useState< Record< string, string > >( {} );

	useOnChange( [ attribute.id, ...attribute.options ].join( '\n' ), () => {
		let isWanted = true;
		void catalog
			.valuesOf( attribute, attribute.options )
			.then( ( found ) => isWanted && setValues( found ) )
			.catch( () => undefined );
		return () => {
			isWanted = false;
		};
	} );

	return values;
}

/**
 * Attributes of its product that a variation does not decide.
 *
 * @param product
 * @param product.productId
 * @param product.variationId
 */
export function useOpenAttributes( {
	productId,
	variationId,
}: {
	productId?: unknown;
	variationId?: unknown;
} ): ProductAttribute[] {
	const catalog = useCatalog();
	const variation =
		typeof variationId === 'number' ? catalog.product( variationId ) : null;
	const parent =
		variation && typeof productId === 'number'
			? catalog.product( productId )
			: null;

	return variation && parent
		? openAttributes( parent.attributes, variation.attributes )
		: [];
}

/**
 * Attributes that a variation leaves open: the merchant sets a value, or the shopper chooses one.
 *
 * @param part A binding or a product of a slot.
 */
export function AttributeFields( part: PartProps ) {
	const open = useOpenAttributes( part.value );

	return open.length > 0 ? (
		<div className="cwchoice-row">
			{ open.map( ( attribute ) => (
				<Attribute
					key={ attribute.axis }
					{ ...part }
					attribute={ attribute }
				/>
			) ) }
		</div>
	) : null;
}

function Attribute( {
	attribute,
	value,
	onChange,
	path,
}: PartProps & { attribute: ProductAttribute } ) {
	const { axis } = attribute;
	const attributes = objectAt( value, 'attributes' );

	return (
		<SelectField
			label={ attribute.name }
			tip={ __(
				'This variation is open for every value. Set one here, or let the shopper choose.',
				'casoware-custom-choices'
			) }
			path={ `${ path }/attributes/${ axis }` }
			value={
				isObject( attributes[ axis ] )
					? ASK
					: textAt( attributes, axis )
			}
			options={ {
				[ ASK ]: __( 'The shopper chooses', 'casoware-custom-choices' ),
				...useValues( attribute ),
			} }
			onChange={ ( next ) =>
				onChange(
					withMembers( value, {
						attributes: {
							...attributes,
							[ axis ]: next === ASK ? { ask: true } : next,
						},
					} )
				)
			}
		/>
	);
}
