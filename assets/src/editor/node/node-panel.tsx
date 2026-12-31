import { __ } from '@wordpress/i18n';
import { productPriceLabel, shownAsLabels, typeLabels } from '../labels';
import { nodeLabel, optionLabel } from '../model/describe';
import { changeType, removeProduct, withNode, withRules } from '../model/edits';
import {
	flagAt,
	type JsonObject,
	listAt,
	numberAt,
	objectsAt,
	textAt,
	withMembers,
} from '../model/json';
import {
	bindingsOf,
	familyOf,
	isHidden as isWithdrawn,
	isMultiple,
	type NodeType,
	offersProducts,
	relatives,
	takesOneOption,
	typeOf,
} from '../model/nodes';
import { BoxSettings } from '../kit/box';
import { withAnswerCount } from '../model/rules';
import { useAnchor } from '../parts/anchors';
import { Id } from '../parts/buttons';
import { useEditor } from '../parts/context';
import { CheckField, Errors, SelectField, TextField } from '../parts/fields';
import { type PartProps, setters } from '../parts/part';
import { NodeActions, useOptionRemoval } from './actions';
import { Bindings } from './bindings';
import { ImageField } from './image';
import { DefaultField, Limits } from './limits';
import { Options } from './options';
import { SlotSettings } from './slot';

interface NodeProps {
	node: JsonObject;
	/** In the document. */
	index: number;
}

/**
 * Everything about one choice.
 *
 * @param props
 * @param props.node
 * @param props.index
 */
export function NodePanel( { node, index }: NodeProps ) {
	const path = `nodes/${ index }`;
	const type = typeOf( node );
	const { id, issues } = useAnchor( path );

	return (
		<div className="cwchoice-panel">
			<div className="cwchoice-panel__head">
				<h2 id={ id } tabIndex={ -1 }>
					{ nodeLabel( node ) }
				</h2>
				<NodeActions index={ index } />
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			{ type ? (
				<NodeSettings node={ node } index={ index } type={ type } />
			) : (
				<p>
					{ __(
						'This screen cannot edit this part yet. It stays as it is.',
						'casoware-custom-choices'
					) }
				</p>
			) }
			<Children node={ node } />
			<Id value={ textAt( node, 'id' ) } />
		</div>
	);
}

const Children = ( { node }: { node: JsonObject } ) =>
	listAt( node, 'children' ).length > 0 ? (
		<section className="cwchoice-section">
			<h3>
				{ __(
					'Questions about the chosen product',
					'casoware-custom-choices'
				) }
			</h3>
			<p>
				{ __(
					'This screen cannot edit them yet. They stay as they are.',
					'casoware-custom-choices'
				) }
			</p>
			<ul className="cwchoice-list">
				{ objectsAt( node, 'children' ).map( ( child, at ) => (
					<li key={ at }>{ nodeLabel( child ) }</li>
				) ) }
			</ul>
		</section>
	) : null;

function NodeSettings( { node, index, type }: NodeProps & { type: NodeType } ) {
	const { edit } = useEditor();
	const path = `nodes/${ index }`;
	const family = familyOf( type );
	const part: PartProps = {
		value: node,
		path,
		onChange: ( next, typing ) =>
			edit( ( document ) => withNode( document, index, next ), typing ),
	};
	const { typed, chosen } = setters( part );
	const [ removeOption, dialog ] = useOptionRemoval( index );
	const types = relatives( type );
	const labels = typeLabels();

	return (
		<>
			<div className="cwchoice-row">
				{ types.length > 1 && (
					<SelectField
						label={ __( 'Type', 'casoware-custom-choices' ) }
						path={ `${ path }/type` }
						value={ type }
						options={ Object.fromEntries(
							types.map( ( one ) => [ one, labels[ one ] ] )
						) }
						onChange={ ( next ) =>
							edit( ( document ) =>
								changeType( document, index, next as NodeType )
							)
						}
					/>
				) }
				{ type !== 'separator' && (
					<TextField
						label={
							type === 'image'
								? __(
										'Alternative text',
										'casoware-custom-choices'
									)
								: __( 'Label', 'casoware-custom-choices' )
						}
						path={ `${ path }/label` }
						value={ textAt( node, 'label' ) }
						focuses={ textAt( node, 'label' ) === '' }
						onChange={ typed( 'label' ) }
					/>
				) }
			</div>
			{ type === 'image' && (
				<ImageField
					label={ __( 'Picture', 'casoware-custom-choices' ) }
					path={ `${ path }/imageId` }
					value={ numberAt( node, 'imageId' ) }
					onChange={ chosen( 'imageId' ) }
				/>
			) }
			{ ( type === 'paragraph' || type === 'html' ) && (
				<TextField
					label={
						type === 'html'
							? __( 'HTML', 'casoware-custom-choices' )
							: __( 'Text', 'casoware-custom-choices' )
					}
					path={ `${ path }/content` }
					value={ textAt( node, 'content' ) }
					lines={ 5 }
					onChange={ typed( 'content' ) }
				/>
			) }
			{ family !== 'display' && <Texts { ...part } family={ family } /> }
			<Flags { ...part } family={ family } />
			{ family === 'choice' && (
				<Options { ...part } type={ type } onRemove={ removeOption } />
			) }
			{ family === 'slot' && (
				<SlotSettings
					{ ...part }
					onRemoveProduct={ ( at ) =>
						edit( ( document ) =>
							removeProduct( document, index, at )
						)
					}
					onSelectChange={ ( next, multiple ) =>
						edit(
							( document ) =>
								withRules(
									withNode( document, index, next ),
									( rule ) =>
										withAnswerCount(
											rule,
											textAt( node, 'id' ),
											multiple
										)
								),
							`${ path }/select/max`
						)
					}
				/>
			) }
			{ family === 'box' && (
				<BoxSettings
					{ ...part }
					onRemoveProduct={ ( at ) =>
						edit( ( document ) =>
							removeProduct( document, index, at )
						)
					}
				/>
			) }
			{ ( family === 'text' ||
				family === 'number' ||
				family === 'toggle' ) && (
				<section className="cwchoice-section">
					<h3>
						{ __(
							'Products that an answer adds',
							'casoware-custom-choices'
						) }
					</h3>
					<Bindings { ...part } type={ type } />
				</section>
			) }
			{ ! offersProducts( type ) && bindingsOf( node ).length > 0 && (
				<ShownAs { ...part } />
			) }
			{ ( node.relativeTo !== undefined ||
				( takesOneOption( node ) &&
					bindingsOf( node ).length > 0 ) ) && (
				<RelativeTo { ...part } />
			) }
			<Answer { ...part } type={ type } />
			{ dialog }
		</>
	);
}

const Texts = ( {
	family,
	...part
}: PartProps & { family: string | null } ) => {
	const { value, path } = part;
	const { typed } = setters( part );

	return (
		<div className="cwchoice-row">
			<TextField
				label={ __( 'Help text', 'casoware-custom-choices' ) }
				path={ `${ path }/help` }
				value={ textAt( value, 'help' ) }
				onChange={ typed( 'help' ) }
			/>
			{ ( family === 'text' || family === 'number' ) && (
				<TextField
					label={ __(
						'Example in the empty field',
						'casoware-custom-choices'
					) }
					path={ `${ path }/placeholder` }
					value={ textAt( value, 'placeholder' ) }
					onChange={ typed( 'placeholder' ) }
				/>
			) }
		</div>
	);
};

const Flags = ( {
	value,
	onChange,
	path,
	family,
}: PartProps & { family: string | null } ) => (
	<div className="cwchoice-flags">
		{ family !== 'display' && (
			<CheckField
				label={ __( 'Required', 'casoware-custom-choices' ) }
				path={ `${ path }/required` }
				value={ flagAt( value, 'required' ) }
				onChange={ ( required ) => onChange( { ...value, required } ) }
			/>
		) }
		<CheckField
			label={ __( 'Hidden from shoppers', 'casoware-custom-choices' ) }
			tip={ __(
				'Takes the choice out of the form without deleting it.',
				'casoware-custom-choices'
			) }
			path={ `${ path }/visible` }
			value={ ! flagAt( value, 'visible', true ) }
			onChange={ ( isHidden ) =>
				onChange(
					withMembers( value, {
						visible: isHidden ? false : undefined,
					} )
				)
			}
		/>
		{ family !== 'display' && ! offersProducts( family ) && (
			<CheckField
				label={ __( 'Private answer', 'casoware-custom-choices' ) }
				tip={ __(
					'Only staff see the answer after the purchase, not the receipt or other plugins.',
					'casoware-custom-choices'
				) }
				path={ `${ path }/privacy` }
				value={ textAt( value, 'privacy' ) === 'private' }
				onChange={ ( isPrivate ) =>
					onChange(
						withMembers( value, {
							privacy: isPrivate ? 'private' : undefined,
						} )
					)
				}
			/>
		) }
	</div>
);

/**
 * What shoppers see of the products that the answers add.
 *
 * @param props
 * @param props.value
 * @param props.onChange
 * @param props.path
 */
const ShownAs = ( { value, onChange, path }: PartProps ) => (
	<div className="cwchoice-row">
		<SelectField
			label={ __( 'Show in the cart', 'casoware-custom-choices' ) }
			tip={ __(
				'As an item, each product has a row with its own name and price. What is charged and taken from the stock is the same either way.',
				'casoware-custom-choices'
			) }
			path={ `${ path }/shownAs` }
			value={ textAt( value, 'shownAs' ) || 'choice' }
			options={ shownAsLabels() }
			onChange={ ( next ) =>
				onChange(
					withMembers( value, {
						shownAs: next === 'choice' ? undefined : next,
					} )
				)
			}
		/>
	</div>
);

/**
 * The option that the amounts of the others are shown relative to.
 *
 * @param part
 */
const RelativeTo = ( part: PartProps ) => {
	const { value, path } = part;
	const now = textAt( value, 'relativeTo' );
	const options = objectsAt( value, 'options' ).filter(
		( option ) => ! isWithdrawn( option ) || option.id === now
	);

	return (
		<div className="cwchoice-row">
			<SelectField
				label={ __(
					'Show amounts relative to',
					'casoware-custom-choices'
				) }
				tip={ __(
					'The other options then say how much more or less they cost than this one. Below the form, its amount is part of the price of the main product. What is charged is the same either way.',
					'casoware-custom-choices'
				) }
				path={ `${ path }/relativeTo` }
				value={ now }
				empty={ productPriceLabel() }
				options={ options.map(
					( option ) =>
						[
							textAt( option, 'id' ),
							optionLabel( option ),
						] as const
				) }
				onChange={ setters( part ).chosen( 'relativeTo' ) }
			/>
		</div>
	);
};

const Answer = ( { type, ...part }: PartProps & { type: NodeType } ) => {
	const family = familyOf( type );

	return family === 'display' || offersProducts( type ) ? null : (
		<section className="cwchoice-section">
			<h3>
				{ family === 'toggle' ||
				( family === 'choice' && ! isMultiple( type ) )
					? __( 'Default', 'casoware-custom-choices' )
					: __( 'Limits', 'casoware-custom-choices' ) }
			</h3>
			<Limits { ...part } type={ type } />
			<DefaultField { ...part } type={ type } />
		</section>
	);
};
