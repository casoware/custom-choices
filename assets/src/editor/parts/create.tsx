import { Button, Modal, Notice } from '@wordpress/components';
import { useId, useState } from '@wordpress/element';
import type { FormEvent } from 'react';
import { __ } from '@wordpress/i18n';
import { money, printScaled } from '../model/amounts';
import type { Product } from '../session/catalog';
import { ApiError } from '../session/error';
import { moneyFormat, settings } from '../settings';
import { AnchorContext, Anchors } from './anchors';
import { useCatalog } from './context';
import { CheckField, MoneyField, SelectField, TextField } from './fields';

/**
 * Creates the product behind a part, so that the author does not have to leave the definition.
 *
 * @param props
 * @param props.name     To start with, such as what was searched for.
 * @param props.onCreate
 * @param props.onClose
 */
export function CreateProduct( {
	name: start,
	onCreate,
	onClose,
}: {
	name: string;
	onCreate: ( product: Product ) => void;
	onClose: () => void;
} ) {
	const id = useId();
	const catalog = useCatalog();
	const [ anchors ] = useState( () => new Anchors() );
	const [ kind, setKind ] = useState< 'part' | 'service' >( 'part' );
	const [ name, setName ] = useState( start );
	const [ sku, setSku ] = useState( '' );
	const [ price, setPrice ] = useState< number | undefined >();
	const [ taxClass, setTaxClass ] = useState( 'standard' );
	const [ publish, setPublish ] = useState( false );
	const [ isBusy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const submit = async ( event: FormEvent ) => {
		event.preventDefault();

		if ( isBusy || anchors.hasWrongText ) {
			return;
		}

		setBusy( true );
		setError( '' );

		try {
			onCreate(
				await catalog.create( {
					kind,
					name,
					sku,
					price:
						price === undefined
							? ''
							: printScaled( price, moneyFormat.decimals, '.' ),
					publish,
					taxClass,
				} )
			);
		} catch ( reason ) {
			setBusy( false );

			if ( ! ( reason instanceof ApiError ) ) {
				throw reason;
			}

			anchors.show( reason.issues );

			if ( ! anchors.focus( reason.issues[ 0 ]?.path ?? '' ) ) {
				setError( reason.message );
			}
		}
	};

	const facts = [
		[
			__( 'Product', 'casoware-custom-choices' ),
			[
				name.trim() || '…',
				sku.trim() || '…',
				price === undefined ? '…' : money( price, moneyFormat ),
			].join( ' · ' ),
		],
		[
			__( 'Status', 'casoware-custom-choices' ),
			publish
				? __( 'Published', 'casoware-custom-choices' )
				: __(
						'Draft, to be published later',
						'casoware-custom-choices'
					),
		],
		[
			__( 'Sold', 'casoware-custom-choices' ),
			__(
				'Only as a part of other products. The shop never lists it.',
				'casoware-custom-choices'
			),
		],
		[
			__( 'Stock', 'casoware-custom-choices' ),
			kind === 'service'
				? __( 'Not counted, not shipped', 'casoware-custom-choices' )
				: __(
						'Not counted until you switch it on in the product',
						'casoware-custom-choices'
					),
		],
	] as const;

	return (
		<Modal
			title={ __( 'Create a product', 'casoware-custom-choices' ) }
			onRequestClose={ onClose }
			size="medium"
			className="cwchoice-dialog cwchoice-create"
			focusOnMount={ false }
		>
			<AnchorContext.Provider value={ anchors }>
				<form noValidate onSubmit={ ( event ) => void submit( event ) }>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<div className="cwchoice-row">
						<SelectField
							label={ __( 'Kind', 'casoware-custom-choices' ) }
							tip={ __(
								'A part is an article that can have stock and is shipped. A service is work, such as engraving, and is never shipped.',
								'casoware-custom-choices'
							) }
							path="kind"
							value={ kind }
							options={ {
								part: __( 'Part', 'casoware-custom-choices' ),
								service: __(
									'Service',
									'casoware-custom-choices'
								),
							} }
							onChange={ ( next ) =>
								setKind(
									next === 'service' ? 'service' : 'part'
								)
							}
						/>
						<TextField
							label={ __( 'Name', 'casoware-custom-choices' ) }
							path="name"
							value={ name }
							onChange={ setName }
							focuses
						/>
					</div>
					<div className="cwchoice-row">
						<TextField
							label={ __( 'SKU', 'casoware-custom-choices' ) }
							path="sku"
							value={ sku }
							onChange={ setSku }
						/>
						<MoneyField
							label={ __( 'Price', 'casoware-custom-choices' ) }
							path="price"
							value={ price }
							onChange={ setPrice }
						/>
						{ settings.taxClasses.length > 0 && (
							<SelectField
								label={ __(
									'Tax class',
									'casoware-custom-choices'
								) }
								path="taxClass"
								value={ taxClass }
								options={ settings.taxClasses.map(
									( { slug, name: label } ) =>
										[ slug, label ] as const
								) }
								onChange={ setTaxClass }
							/>
						) }
					</div>
					{ settings.canPublish && (
						<CheckField
							label={ __(
								'Publish it now',
								'casoware-custom-choices'
							) }
							tip={ __(
								'A definition can be published only when all its products are.',
								'casoware-custom-choices'
							) }
							value={ publish }
							onChange={ setPublish }
						/>
					) }
					<section aria-labelledby={ id }>
						<h2 id={ id }>
							{ __(
								'What will be created',
								'casoware-custom-choices'
							) }
						</h2>
						<dl className="cwchoice-create__result">
							{ facts.map( ( [ term, text ] ) => (
								<div key={ term }>
									<dt>{ term }</dt>
									<dd>{ text }</dd>
								</div>
							) ) }
						</dl>
					</section>
					<div className="cwchoice-dialog__buttons">
						<Button
							variant="tertiary"
							size="compact"
							onClick={ onClose }
						>
							{ __( 'Back', 'casoware-custom-choices' ) }
						</Button>
						<Button
							type="submit"
							variant="primary"
							size="compact"
							isBusy={ isBusy }
						>
							{ __(
								'Create and choose',
								'casoware-custom-choices'
							) }
						</Button>
					</div>
				</form>
			</AnchorContext.Provider>
		</Modal>
	);
}
