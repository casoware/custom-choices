import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { isObject, objectAt, textAt, withMembers } from '../model/json';
import { queryOf, request } from '../session/api';
import type { ProductAttribute } from '../session/catalog';
import { useCatalog, useOnChange } from '../parts/context';
import { SelectField } from '../parts/fields';
import type { PartProps } from '../parts/part';

const ASK = '\u0000ask';

/**
 * The values of an attribute as the shop stores them, with their names.
 *
 * @param attribute Of the variable product.
 */
export function useValues(
	attribute: ProductAttribute
): Record< string, string > {
	const names = attribute.options ?? [];
	const [ slugs, setSlugs ] = useState< Record< string, string > >( {} );

	useOnChange( attribute.id, () => {
		if ( attribute.id === 0 ) {
			return;
		}

		void request< { name: string; slug: string }[] >(
			`wc/v3/products/attributes/${ attribute.id }/terms${ queryOf( {
				per_page: 100,
				_fields: 'name,slug',
			} ) }`
		)
			.then( ( terms ) =>
				setSlugs(
					Object.fromEntries(
						terms
							.filter( ( { name } ) => names.includes( name ) )
							.map( ( { name, slug } ) => [ slug, name ] )
					)
				)
			)
			.catch( () => setSlugs( {} ) );
	} );

	return attribute.id === 0
		? Object.fromEntries( names.map( ( name ) => [ name, name ] ) )
		: slugs;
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

	if ( ! variation || ! parent ) {
		return [];
	}

	const settled = new Set(
		variation.attributes
			.filter( ( { option } ) => option )
			.map( ( { slug } ) => slug )
	);

	return parent.attributes.filter(
		( attribute ) => attribute.variation && ! settled.has( attribute.slug )
	);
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
					key={ attribute.slug }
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
	const axis = attribute.slug ?? attribute.name;
	const attributes = objectAt( value, 'attributes' );
	const chosen = attributes[ axis ];
	const asks = chosen === undefined || isObject( chosen );

	return (
		<SelectField
			label={ attribute.name }
			tip={ __(
				'This variation is open for every value. Set one here, or let the shopper choose.',
				'casoware-custom-choices'
			) }
			path={ `${ path }/attributes/${ axis }` }
			value={ asks ? ASK : textAt( attributes, axis ) }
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
