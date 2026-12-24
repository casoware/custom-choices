import { __ } from '@wordpress/i18n';
import { charsetLabels } from '../labels';
import { optionLabel } from '../model/describe';
import {
	listAt,
	numberAt,
	objectAt,
	objectsAt,
	textAt,
	withMembers,
} from '../model/json';
import { familyOf, isMultiple, type NodeType } from '../model/nodes';
import { useAnchor } from '../parts/anchors';
import { Checks } from '../parts/checks';
import {
	DecimalField,
	Errors,
	IntegerField,
	SelectField,
	TextField,
} from '../parts/fields';
import { type PartProps, setters } from '../parts/part';

/**
 * What an answer has to be like.
 *
 * @param props
 * @param props.type Of the node.
 */
export function Limits( { type, ...node }: PartProps & { type: NodeType } ) {
	const constraints = objectAt( node.value, 'constraints' );
	const path = `${ node.path }/constraints`;
	const { id, issues } = useAnchor( path );
	const family = familyOf( type );
	const { typed, chosen } = setters( {
		value: constraints,
		path,
		onChange: ( next, typing ) =>
			node.onChange(
				withMembers( node.value, {
					constraints:
						Object.keys( next ).length > 0 ? next : undefined,
				} ),
				typing
			),
	} );
	const integer = ( key: string, label: string, tip?: string ) => (
		<IntegerField
			label={ label }
			tip={ tip }
			path={ `${ path }/${ key }` }
			value={ numberAt( constraints, key ) }
			onChange={ typed( key ) }
		/>
	);
	const decimal = ( key: string, label: string ) => (
		<DecimalField
			label={ label }
			path={ `${ path }/${ key }` }
			value={ textAt( constraints, key ) || undefined }
			onChange={ typed( key ) }
		/>
	);

	if ( ! family || ( family === 'choice' && ! isMultiple( type ) ) ) {
		return null;
	}

	return (
		<div id={ id } tabIndex={ -1 }>
			<div className="cwchoice-row">
				{ family === 'text' && (
					<>
						{ integer(
							'minGraphemes',
							__( 'Fewest characters', 'casoware-custom-choices' )
						) }
						{ integer(
							'maxGraphemes',
							__( 'Most characters', 'casoware-custom-choices' )
						) }
						<SelectField
							label={ __(
								'Characters',
								'casoware-custom-choices'
							) }
							path={ `${ path }/charset` }
							value={ textAt( constraints, 'charset' ) || 'any' }
							options={ charsetLabels() }
							onChange={ ( next ) =>
								chosen( 'charset' )(
									next === 'any' ? undefined : next
								)
							}
						/>
					</>
				) }
				{ family === 'number' && (
					<>
						{ decimal(
							'min',
							__( 'Smallest value', 'casoware-custom-choices' )
						) }
						{ decimal(
							'max',
							__( 'Largest value', 'casoware-custom-choices' )
						) }
						{ decimal(
							'step',
							__( 'In steps of', 'casoware-custom-choices' )
						) }
						{ integer(
							'scale',
							__( 'Decimal places', 'casoware-custom-choices' ),
							__(
								'More are refused, not rounded. At most 6.',
								'casoware-custom-choices'
							)
						) }
					</>
				) }
				{ family === 'choice' && (
					<>
						{ integer(
							'minSelected',
							__( 'Fewest options', 'casoware-custom-choices' ),
							__(
								'As soon as one is chosen.',
								'casoware-custom-choices'
							)
						) }
						{ integer(
							'maxSelected',
							__( 'Most options', 'casoware-custom-choices' )
						) }
					</>
				) }
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</div>
	);
}

/**
 * The answer that is there when the form is shown for the first time.
 *
 * @param props
 * @param props.type Of the node.
 */
export function DefaultField( {
	type,
	...part
}: PartProps & { type: NodeType } ) {
	const { value: node, path } = part;
	const { typed, chosen } = setters( part );
	const label = __( 'Selected at first', 'casoware-custom-choices' );
	const at = `${ path }/default`;
	const now = node.default;
	const options = objectsAt( node, 'options' ).map(
		( option ) => [ textAt( option, 'id' ), optionLabel( option ) ] as const
	);

	switch ( familyOf( type ) ) {
		case 'toggle':
			return (
				<SelectField
					label={ label }
					path={ at }
					value={ typeof now === 'boolean' ? String( now ) : '' }
					empty={ __( 'Untouched', 'casoware-custom-choices' ) }
					options={ {
						true: __( 'Yes', 'casoware-custom-choices' ),
						false: __( 'No', 'casoware-custom-choices' ),
					} }
					onChange={ ( next ) =>
						chosen( 'default' )(
							next === '' ? undefined : next === 'true'
						)
					}
				/>
			);

		case 'number':
			return (
				<DecimalField
					label={ __( 'Value at first', 'casoware-custom-choices' ) }
					path={ at }
					value={ textAt( node, 'default' ) || undefined }
					onChange={ typed( 'default' ) }
				/>
			);

		case 'text':
			return (
				<TextField
					label={ __( 'Text at first', 'casoware-custom-choices' ) }
					path={ at }
					value={ textAt( node, 'default' ) }
					lines={ type === 'textarea' ? 3 : 1 }
					onChange={ typed( 'default' ) }
				/>
			);

		case 'choice': {
			if ( ! isMultiple( type ) ) {
				return (
					<SelectField
						label={ label }
						path={ at }
						value={ textAt( node, 'default' ) }
						empty={ __( 'None', 'casoware-custom-choices' ) }
						options={ Object.fromEntries( options ) }
						onChange={ chosen( 'default' ) }
					/>
				);
			}

			return (
				<Checks
					label={ label }
					path={ at }
					items={ options.map( ( [ key, text ] ) => ( {
						key,
						text,
					} ) ) }
					chosen={ listAt( node, 'default' ) }
					onChange={ ( next ) =>
						chosen( 'default' )(
							next.length > 0 ? next : undefined
						)
					}
				/>
			);
		}

		default:
			return null;
	}
}
