import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { named, outcomeLabels } from '../labels';
import { optionLabel } from '../model/describe';
import {
	flagAt,
	type JsonObject,
	listAt,
	moveItem,
	numberAt,
	objectsAt,
	textAt,
	withItem,
	withMembers,
} from '../model/json';
import { newOption } from '../model/nodes';
import { useAnchor } from '../parts/anchors';
import { Id, MoveButtons, RemoveButton } from '../parts/buttons';
import { CheckField, Errors, SelectField, TextField } from '../parts/fields';
import { type PartProps, setters } from '../parts/part';
import { Bindings } from './bindings';
import { ImageField } from './image';

/**
 * The options of a choice.
 *
 * @param props
 * @param props.value
 * @param props.onChange
 * @param props.path
 * @param props.type     Of the node.
 * @param props.onRemove Takes one out, with everything that names it.
 */
export function Options( {
	value: node,
	onChange,
	path,
	type,
	onRemove,
}: PartProps & { type: string; onRemove: ( index: number ) => void } ) {
	const all = listAt( node, 'options' );
	const options = objectsAt( node, 'options' );
	const { id, issues } = useAnchor( `${ path }/options` );
	const [ added, setAdded ] = useState( '' );
	const write = ( next: readonly JsonObject[ string ][], typing?: string ) =>
		onChange( { ...node, options: [ ...next ] }, typing );

	return (
		<section
			className="cwchoice-section"
			aria-labelledby={ `${ id }-title` }
		>
			<h3 id={ `${ id }-title` }>
				{ __( 'Options', 'casoware-custom-choices' ) }
			</h3>
			<div id={ id } tabIndex={ -1 }>
				<Errors
					id={ `${ id }-errors` }
					messages={ issues.map( ( { message } ) => message ) }
				/>
			</div>
			<ol className="cwchoice-options">
				{ options.map( ( option, index ) => (
					<Option
						key={ `${ option.id }` }
						value={ option }
						path={ `${ path }/options/${ index }` }
						type={ type }
						index={ index }
						count={ options.length }
						isNew={ added !== '' && added === option.id }
						onChange={ ( next, typing ) =>
							write( withItem( all, index, next ), typing )
						}
						onMove={ ( to ) => write( moveItem( all, index, to ) ) }
						onRemove={ () => onRemove( index ) }
					/>
				) ) }
			</ol>
			<Button
				variant="secondary"
				size="compact"
				onClick={ () => {
					const option = newOption();
					setAdded( textAt( option, 'id' ) );
					write( [ ...all, option ] );
				} }
			>
				{ __( 'Add an option', 'casoware-custom-choices' ) }
			</Button>
		</section>
	);
}

function Option( {
	type,
	index,
	count,
	isNew,
	onMove,
	onRemove,
	...part
}: PartProps & {
	type: string;
	index: number;
	count: number;
	isNew: boolean;
	onMove: ( to: number ) => void;
	onRemove: () => void;
} ) {
	const { value, onChange, path } = part;
	const { typed, chosen } = setters( part );
	const outcome = textAt( value, 'outcome' );
	const { id, issues } = useAnchor( path );
	const name = optionLabel( value );
	const hasDetails =
		[ 'help', 'code', 'imageId', 'color' ].some(
			( key ) => value[ key ] !== undefined
		) || ! flagAt( value, 'visible', true );
	const [ isOpen, setOpen ] = useState( hasDetails );

	return (
		<li className="cwchoice-option" id={ id } tabIndex={ -1 }>
			<div className="cwchoice-option__head">
				<TextField
					label={ __( 'Label', 'casoware-custom-choices' ) }
					path={ `${ path }/label` }
					value={ textAt( value, 'label' ) }
					focuses={ isNew }
					onChange={ ( label ) =>
						onChange( { ...value, label }, `${ path }/label` )
					}
				/>
				<SelectField
					label={ __( 'Effect', 'casoware-custom-choices' ) }
					path={ `${ path }/outcome` }
					value={ outcome }
					options={ outcomeLabels() }
					onChange={ ( next ) =>
						onChange(
							withMembers( value, {
								outcome: next,
								bindings:
									next === 'bindings'
										? listAt( value, 'bindings' )
										: undefined,
							} )
						)
					}
				/>
				<span className="cwchoice-option__buttons">
					<MoveButtons
						name={ name }
						index={ index }
						count={ count }
						onMove={ onMove }
					/>
					<RemoveButton name={ name } onClick={ onRemove } />
					<Button
						variant="tertiary"
						size="small"
						aria-expanded={ isOpen }
						aria-label={ named(
							__( 'Details', 'casoware-custom-choices' ),
							name
						) }
						onClick={ () => setOpen( ! isOpen ) }
					>
						{ __( 'Details', 'casoware-custom-choices' ) }
					</Button>
				</span>
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			{ outcome === 'bindings' ? (
				<Bindings { ...part } type={ type } isRequired />
			) : (
				<TextField
					label={ __(
						'Note for production',
						'casoware-custom-choices'
					) }
					tip={ __(
						'Staff read it on the order, for example which length to use.',
						'casoware-custom-choices'
					) }
					path={ `${ path }/instruction` }
					value={ textAt( value, 'instruction' ) }
					onChange={ typed( 'instruction' ) }
				/>
			) }
			{ isOpen && (
				<div className="cwchoice-option__details">
					<TextField
						label={ __( 'Help text', 'casoware-custom-choices' ) }
						path={ `${ path }/help` }
						value={ textAt( value, 'help' ) }
						onChange={ typed( 'help' ) }
					/>
					<div className="cwchoice-row">
						<TextField
							label={ __(
								'Internal code',
								'casoware-custom-choices'
							) }
							path={ `${ path }/code` }
							value={ textAt( value, 'code' ) }
							onChange={ typed( 'code' ) }
						/>
						{ outcome === 'bindings' && (
							<TextField
								label={ __(
									'Note for production',
									'casoware-custom-choices'
								) }
								path={ `${ path }/instruction` }
								value={ textAt( value, 'instruction' ) }
								onChange={ typed( 'instruction' ) }
							/>
						) }
					</div>
					<div className="cwchoice-row">
						<ImageField
							label={ __( 'Picture', 'casoware-custom-choices' ) }
							path={ `${ path }/imageId` }
							value={ numberAt( value, 'imageId' ) }
							onChange={ chosen( 'imageId' ) }
						/>
						{ type === 'swatch' && (
							<ColorField
								path={ `${ path }/color` }
								value={ textAt( value, 'color' ) }
								onChange={ typed( 'color' ) }
							/>
						) }
					</div>
					<CheckField
						label={ __(
							'Not offered any more',
							'casoware-custom-choices'
						) }
						tip={ __(
							'Shoppers cannot choose it. Older orders keep it.',
							'casoware-custom-choices'
						) }
						path={ `${ path }/visible` }
						value={ ! flagAt( value, 'visible', true ) }
						onChange={ ( isGone ) =>
							onChange(
								withMembers( value, {
									visible: isGone ? false : undefined,
								} )
							)
						}
					/>
					<Id value={ textAt( value, 'id' ) } />
				</div>
			) }
		</li>
	);
}

function ColorField( {
	path,
	value,
	onChange,
}: {
	path: string;
	value: string;
	onChange: ( value: string | undefined ) => void;
} ) {
	const label = __( 'Color', 'casoware-custom-choices' );
	const { id, issues } = useAnchor( path );

	return (
		<div className="cwchoice-control">
			<div className="cwchoice-control__label">
				<label htmlFor={ id }>{ label }</label>
			</div>
			<div className="cwchoice-image">
				<input
					id={ id }
					type="color"
					value={ value || '#ffffff' }
					onChange={ ( event ) =>
						onChange( event.target.value.toLowerCase() )
					}
				/>
				<code>
					{ value || __( 'none', 'casoware-custom-choices' ) }
				</code>
				{ value && (
					<Button
						variant="tertiary"
						size="compact"
						onClick={ () => onChange( undefined ) }
						aria-label={ named(
							__( 'Remove', 'casoware-custom-choices' ),
							label
						) }
					>
						{ __( 'Remove', 'casoware-custom-choices' ) }
					</Button>
				) }
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</div>
	);
}
