import { useBlockProps } from '@wordpress/block-editor';
import { registerBlockType } from '@wordpress/blocks';
import { ComboboxControl, Placeholder } from '@wordpress/components';
import { useEntityRecords } from '@wordpress/core-data';
// WordPress loads both; nothing of them is installed or bundled here.
// eslint-disable-next-line import/no-extraneous-dependencies
import { createElement, useState } from '@wordpress/element';
// eslint-disable-next-line import/no-extraneous-dependencies
import { __ } from '@wordpress/i18n';
import metadata from './block.json';

interface Product {
	id: number;
	title: { rendered: string };
}

interface Props {
	attributes: { productId: number };
	setAttributes: ( attributes: { productId: number } ) => void;
	context: { postType?: string };
}

const FIELDS = { status: 'publish', _fields: 'id,title' };

/**
 * Product names come with entities.
 *
 * @param html
 */
const plain = ( html: string ) =>
	new DOMParser().parseFromString( html, 'text/html' ).body.textContent ?? '';

/**
 * In the editor the block only asks which product it is for. The form is the business of the shop.
 *
 * @param props
 */
function Edit( props: Props ) {
	const { productId } = props.attributes;
	const { postType } = props.context;
	const [ search, setSearch ] = useState( '' );
	const { records: found } = useEntityRecords< Product >(
		'postType',
		'product',
		{ ...FIELDS, search, per_page: 20 }
	);
	const { records: chosen } = useEntityRecords< Product >(
		'postType',
		'product',
		{ ...FIELDS, include: [ productId ] }
	);
	const products = new Map(
		[ ...( chosen ?? [] ), ...( found ?? [] ) ].map( ( product ) => [
			product.id,
			plain( product.title.rendered ),
		] )
	);

	return createElement(
		'div',
		useBlockProps(),
		createElement(
			Placeholder,
			{
				icon: 'forms',
				label: __( 'Product configurator', 'casoware-custom-choices' ),
				instructions: __(
					'Shoppers see the form of this product here, with its choices, quantity and button.',
					'casoware-custom-choices'
				),
			},
			createElement( ComboboxControl, {
				label: __( 'Product', 'casoware-custom-choices' ),
				help:
					postType === 'product' || postType === undefined
						? __(
								'Without a product, the block shows the one of the page.',
								'casoware-custom-choices'
							)
						: '',
				value: productId ? String( productId ) : '',
				options: [ ...products ].map( ( [ id, name ] ) => ( {
					value: String( id ),
					label: `${ name } (#${ id })`,
				} ) ),
				onChange: ( value: string | null ) =>
					props.setAttributes( { productId: Number( value ?? 0 ) } ),
				onFilterValueChange: setSearch,
				__next40pxDefaultSize: true,
			} )
		)
	);
}

registerBlockType( metadata.name, { edit: Edit, save: () => null } );
