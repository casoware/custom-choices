import { __ } from '@wordpress/i18n';
import { isObject, objectAt, textAt, withMembers } from '../model/json';
import type { ProductAttribute } from '../session/attributes';
import { useCatalog } from '../parts/context';
import { SelectField } from '../parts/fields';
import type { PartProps } from '../parts/part';

const ASK = '\u0000ask';

/**
 * The values of an attribute as a definition stores them, with their names.
 *
 * @param attribute
 */
export const valuesOf = ( attribute: ProductAttribute ) =>
	attribute.values.map( ( { value, name } ) => [ value, name ] as const );

/**
 * Attributes of its product that a variation does not decide.
 *
 * @param variation ID, when there is one.
 */
export function useOpenAttributes( variation: unknown ): ProductAttribute[] {
	const catalog = useCatalog();
	const product =
		typeof variation === 'number' ? catalog.product( variation ) : null;

	return product?.attributes.filter( ( { isOpen } ) => isOpen ) ?? [];
}

/**
 * Attributes that a variation leaves open: the merchant sets a value, or the shopper chooses one.
 *
 * @param part A binding or a product of a slot.
 */
export function AttributeFields( part: PartProps ) {
	const open = useOpenAttributes( part.value.variationId );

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
			options={ [
				[ ASK, __( 'The shopper chooses', 'casoware-custom-choices' ) ],
				...valuesOf( attribute ),
			] }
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
