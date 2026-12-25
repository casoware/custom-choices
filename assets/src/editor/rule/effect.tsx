import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { effectLabels } from '../labels';
import { nodeLabel, optionLabel } from '../model/describe';
import {
	isObject,
	type JsonObject,
	listAt,
	numberAt,
	objectsAt,
	textAt,
	withMembers,
} from '../model/json';
import { offersProducts, typeOf } from '../model/nodes';
import { canAim, nodesForRules, productIds } from '../model/operators';
import {
	EFFECTS,
	type EffectName,
	type EffectTarget,
	targetOf,
} from '../model/rules';
import { useAnchor } from '../parts/anchors';
import { RemoveButton } from '../parts/buttons';
import { Checks } from '../parts/checks';
import { useEditor } from '../parts/context';
import {
	Errors,
	IntegerField,
	type OptionGroup,
	SelectField,
} from '../parts/fields';
import type { PartProps } from '../parts/part';

const isEffect = ( name: string ): name is EffectName =>
	( EFFECTS as readonly string[] ).includes( name );

const namesProducts = ( effect: EffectName ) =>
	effect === 'allowOnly' || effect === 'exclude';

const keyOf = ( { word, node, option }: EffectTarget ) =>
	[ word, node, option ].filter( Boolean ).join( ':' );

function readAim( key: string ): JsonObject {
	const [ word = '', node = '', option ] = key.split( ':' );
	return { [ word ]: node, ...( option ? { option } : {} ) };
}

/**
 * What an effect can be about, by a key that readAim() understands.
 *
 * @param document
 * @param effect
 */
function aims( document: JsonObject, effect: EffectName ): OptionGroup[] {
	const nodes = nodesForRules( document );
	const key = ( node: JsonObject, option?: JsonObject ) =>
		keyOf( {
			word: offersProducts( typeOf( node ) ) ? 'slot' : 'field',
			node: textAt( node, 'id' ),
			...( option ? { option: textAt( option, 'id' ) } : {} ),
		} );

	return [
		{
			label: __( 'Choices', 'casoware-custom-choices' ),
			options: Object.fromEntries(
				nodes
					.filter( ( node ) => canAim( effect, node ) )
					.map( ( node ) => [ key( node ), nodeLabel( node ) ] )
			),
		},
		...nodes
			.filter( ( node ) => canAim( effect, node, true ) )
			.map( ( node ) => ( {
				label: nodeLabel( node ),
				options: Object.fromEntries(
					objectsAt( node, 'options' ).map( ( option ) => [
						key( node, option ),
						optionLabel( option ),
					] )
				),
			} ) ),
	].filter( ( { options } ) => Object.keys( options ).length > 0 );
}

/**
 * Another effect, about the same target when it can have it.
 *
 * @param document
 * @param effect
 * @param before   The target until now.
 */
function startEffect(
	document: JsonObject,
	effect: EffectName,
	before: JsonObject = {}
): JsonObject {
	const keys = aims( document, effect ).flatMap( ( { options } ) =>
		Object.keys( options )
	);
	const aim = targetOf( before );
	const same = aim ? keyOf( aim ) : '';
	const isSame = keys.includes( same );

	return {
		[ effect ]: {
			...readAim( isSame ? same : ( keys[ 0 ] ?? 'slot:' ) ),
			...( namesProducts( effect )
				? { products: isSame ? listAt( before, 'products' ) : [] }
				: {} ),
			...( effect === 'units' ? { min: 1 } : {} ),
		},
	};
}

export const newEffect = ( document: JsonObject ) =>
	startEffect( document, 'hide' );

/**
 * What a rule does.
 *
 * @param props
 * @param props.value
 * @param props.onChange
 * @param props.path
 * @param props.onRemove Undefined for the only one.
 */
export function EffectEditor( {
	value,
	onChange,
	path,
	onRemove,
}: PartProps & { onRemove?: ( () => void ) | undefined } ) {
	const { document, words } = useEditor();
	const { id, issues } = useAnchor( path );
	const [ name = '', ...others ] = Object.keys( value );
	const target = value[ name ];
	const aim = isObject( target ) ? targetOf( target ) : null;
	const text = words.effect( value );
	const errors = (
		<Errors
			id={ `${ id }-errors` }
			messages={ issues.map( ( { message } ) => message ) }
		/>
	);

	if (
		others.length > 0 ||
		! isEffect( name ) ||
		! isObject( target ) ||
		! aim
	) {
		return (
			<div
				className="cwchoice-condition cwchoice-foreign"
				id={ id }
				tabIndex={ -1 }
			>
				<p>
					{ text ||
						__(
							'This screen does not know this effect. It stays as it is.',
							'casoware-custom-choices'
						) }
				</p>
				{ onRemove && (
					<Button
						variant="tertiary"
						size="compact"
						isDestructive
						onClick={ onRemove }
					>
						{ __( 'Delete', 'casoware-custom-choices' ) }
					</Button>
				) }
				{ errors }
			</div>
		);
	}

	const write = ( next: JsonObject, typing?: string ) =>
		onChange( { [ name ]: next }, typing );

	return (
		<fieldset className="cwchoice-condition" id={ id } tabIndex={ -1 }>
			<legend className="screen-reader-text">{ text }</legend>
			<SelectField
				label={ __( 'What happens', 'casoware-custom-choices' ) }
				hideLabel
				value={ name }
				options={ effectLabels() }
				onChange={ ( next ) =>
					isEffect( next ) &&
					onChange( startEffect( document, next, target ) )
				}
			/>
			<SelectField
				label={ __( 'With', 'casoware-custom-choices' ) }
				hideLabel
				value={ keyOf( aim ) }
				options={ aims( document, name ) }
				onChange={ ( next ) =>
					write( {
						...readAim( next ),
						...( namesProducts( name ) ? { products: [] } : {} ),
						...( name === 'units'
							? withMembers(
									{},
									{ min: target.min, max: target.max }
								)
							: {} ),
					} )
				}
			/>
			{ namesProducts( name ) && (
				<ProductChecks
					offered={ productIds( words.find( aim.node ) ) }
					chosen={ listAt( target, 'products' ).map( Number ) }
					onChange={ ( products ) =>
						write( { ...target, products } )
					}
				/>
			) }
			{ name === 'units' && (
				<>
					<IntegerField
						label={ __( 'At least', 'casoware-custom-choices' ) }
						value={ numberAt( target, 'min' ) }
						onChange={ ( min ) =>
							write(
								withMembers( target, { min } ),
								`${ path }/min`
							)
						}
					/>
					<IntegerField
						label={ __( 'At most', 'casoware-custom-choices' ) }
						value={ numberAt( target, 'max' ) }
						onChange={ ( max ) =>
							write(
								withMembers( target, { max } ),
								`${ path }/max`
							)
						}
					/>
				</>
			) }
			{ onRemove && <RemoveButton name={ text } onClick={ onRemove } /> }
			{ errors }
		</fieldset>
	);
}

function ProductChecks( {
	offered,
	chosen,
	onChange,
}: {
	offered: number[];
	chosen: number[];
	onChange: ( products: number[] ) => void;
} ) {
	const { catalog } = useEditor();
	const all = [ ...new Set( [ ...offered, ...chosen ] ) ];

	return (
		<Checks
			label={ __( 'Products', 'casoware-custom-choices' ) }
			hideLabel
			items={ all.map( ( key ) => ( {
				key,
				text: catalog.productName( key ),
			} ) ) }
			chosen={ chosen }
			onChange={ onChange }
		/>
	);
}
