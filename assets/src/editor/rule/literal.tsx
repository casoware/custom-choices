import { __ } from '@wordpress/i18n';
import type { Operand } from '../model/conditions';
import { optionLabel } from '../model/describe';
import { type Json, type JsonObject, objectsAt, textAt } from '../model/json';
import { type LiteralKind, productIds } from '../model/operators';
import { useValues } from '../node/attributes';
import { Checks } from '../parts/checks';
import { useEditor } from '../parts/context';
import {
	DecimalField,
	IntegerField,
	SelectField,
	TextField,
} from '../parts/fields';
import { ProductButton, ProductName } from '../parts/products';
import type { ProductAttribute } from '../session/attributes';
import { settings } from '../settings';

interface LiteralProps {
	kind: LiteralKind;
	operand: Operand;
	node: JsonObject | undefined;
	/** The attribute of the main product, when it is known. */
	attribute: ProductAttribute | undefined;
	value: Json;
	onChange: ( value: Json, isTyping?: boolean ) => void;
	/** Whether a list is wanted. */
	isList: boolean;
}

/**
 * What a condition compares with.
 *
 * @param props
 */
export function Literal( props: LiteralProps ) {
	const { kind, operand, node, attribute, value, onChange, isList } = props;
	const { catalog } = useEditor();
	const label = __( 'Value', 'casoware-custom-choices' );
	const single = Array.isArray( value ) ? ( value[ 0 ] ?? '' ) : value;
	const typed = ( next: Json | undefined ) => onChange( next ?? '', true );

	if ( kind === 'option' ) {
		return (
			<Choices
				{ ...props }
				items={ objectsAt( node, 'options' ).map( ( option ) => [
					textAt( option, 'id' ),
					optionLabel( option ),
				] ) }
			/>
		);
	}

	if ( kind === 'role' ) {
		return (
			<Choices
				{ ...props }
				items={ settings.roles.map( ( { slug, name } ) => [
					slug,
					name,
				] ) }
			/>
		);
	}

	if ( kind === 'boolean' ) {
		return (
			<SelectField
				label={ label }
				hideLabel
				value={ String( single ) }
				options={ {
					true: __( 'Yes', 'casoware-custom-choices' ),
					false: __( 'No', 'casoware-custom-choices' ),
				} }
				onChange={ ( next ) => onChange( next === 'true' ) }
			/>
		);
	}

	if ( kind === 'product' ) {
		return operand.source === 'slot' ? (
			<Choices
				{ ...props }
				items={ productIds( node ).map( ( id ) => [
					id,
					catalog.productName( id ),
				] ) }
			/>
		) : (
			<Products { ...props } />
		);
	}

	if ( attribute ) {
		return <AttributeValue { ...props } attribute={ attribute } />;
	}

	if ( isList ) {
		return (
			<ListField
				value={ Array.isArray( value ) ? value : [ value ] }
				isNumeric={ kind !== 'text' }
				onChange={ onChange }
			/>
		);
	}

	if ( kind === 'integer' ) {
		return (
			<IntegerField
				label={ label }
				hideLabel
				value={ typeof single === 'number' ? single : undefined }
				onChange={ typed }
			/>
		);
	}

	return kind === 'number' ? (
		<DecimalField
			label={ label }
			hideLabel
			value={ single === '' ? undefined : String( single ) }
			onChange={ typed }
		/>
	) : (
		<TextField
			label={ label }
			hideLabel
			value={ String( single ) }
			onChange={ typed }
		/>
	);
}

const AttributeValue = (
	props: LiteralProps & { attribute: ProductAttribute }
) => (
	<Choices
		{ ...props }
		items={ Object.entries( useValues( props.attribute ) ) }
	/>
);

type Item = readonly [ string | number, string ];

/**
 * One of some values, or several of them.
 *
 * @param props
 * @param props.items
 * @param props.value
 * @param props.onChange
 * @param props.isList
 */
function Choices( {
	items,
	value,
	onChange,
	isList,
}: LiteralProps & { items: Item[] } ) {
	const label = __( 'Value', 'casoware-custom-choices' );

	if ( ! isList ) {
		return (
			<SelectField
				label={ label }
				hideLabel
				value={ value === 0 ? '' : String( value ) }
				options={ Object.fromEntries( items ) }
				onChange={ ( next ) =>
					onChange(
						items.find(
							( [ key ] ) => String( key ) === next
						)?.[ 0 ] ?? next
					)
				}
			/>
		);
	}

	const chosen = Array.isArray( value ) ? value : [ value ];
	const known = items.map( ( [ key ] ) => key );
	const all: Item[] = [
		...items,
		// What the document names and the node does not have, so that it can be taken out.
		...chosen
			.filter(
				( one ): one is string | number =>
					( typeof one === 'string' || typeof one === 'number' ) &&
					one !== '' &&
					one !== 0 &&
					! known.includes( one )
			)
			.map( ( one ): Item => [ one, String( one ) ] ),
	];

	return (
		<Checks
			label={ label }
			hideLabel
			items={ all.map( ( [ key, text ] ) => ( { key, text } ) ) }
			chosen={ chosen }
			onChange={ onChange }
		/>
	);
}

function Products( { operand, value, onChange, isList }: LiteralProps ) {
	const chosen = ( Array.isArray( value ) ? value : [ value ] ).filter(
		( id ): id is number => typeof id === 'number' && id > 0
	);

	return (
		<div className="cwchoice-literals">
			{ chosen.map( ( id ) => (
				<ProductName key={ id } id={ id } />
			) ) }
			<ProductButton
				label={
					chosen.length > 0 && ! isList
						? __( 'Replace', 'casoware-custom-choices' )
						: __( 'Choose a product', 'casoware-custom-choices' )
				}
				allowsParents={ operand.name === 'productId' }
				onPick={ ( choice ) => {
					const id =
						operand.name === 'productId'
							? choice.productId
							: ( choice.variationId ?? choice.productId );
					onChange(
						isList ? [ ...new Set( [ ...chosen, id ] ) ] : id
					);
				} }
			/>
			{ isList && chosen.length > 0 && (
				<button
					type="button"
					className="button-link"
					onClick={ () => onChange( [] ) }
				>
					{ __( 'Clear', 'casoware-custom-choices' ) }
				</button>
			) }
		</div>
	);
}

/**
 * Values in lines, because a text can have commas.
 *
 * @param props
 * @param props.value
 * @param props.isNumeric Whether the lines are numbers.
 * @param props.onChange
 */
const ListField = ( {
	value,
	isNumeric,
	onChange,
}: {
	value: Json[];
	isNumeric: boolean;
	onChange: ( value: Json, isTyping?: boolean ) => void;
} ) => (
	<TextField
		label={ __( 'Values, one per line', 'casoware-custom-choices' ) }
		value={ value.map( String ).join( '\n' ) }
		lines={ 3 }
		onChange={ ( text ) =>
			onChange(
				text.split( '\n' ).map( ( line ): Json => {
					const number = Number( line );
					return isNumeric &&
						/^-?[1-9][0-9]*$|^0$/.test( line ) &&
						Number.isSafeInteger( number )
						? number
						: line;
				} ),
				true
			)
		}
	/>
);
