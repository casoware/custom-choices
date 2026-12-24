import { Button } from '@wordpress/components';
import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { hostLabels, operatorLabels } from '../labels';
import {
	canSplit,
	type Condition,
	isComparison,
	type Operand,
	type OperandSource,
	printCondition,
	readCondition,
	splitCondition,
} from '../model/conditions';
import { nodeLabel } from '../model/describe';
import {
	type Json,
	type JsonObject,
	numberAt,
	objectAt,
	objectsAt,
	textAt,
	withItem,
} from '../model/json';
import { takesInput, typeOf } from '../model/nodes';
import { comparisonOf, firstLiteral, nodesForRules } from '../model/operators';
import { useEditor } from '../parts/context';
import { type OptionGroup, SelectField, TextField } from '../parts/fields';
import type { PartProps } from '../parts/part';
import type { ProductAttribute } from '../session/catalog';
import { Literal } from './literal';

const TODAY = 'today:';
const ATTRIBUTE = 'attribute:';

const operandOf = ( node: JsonObject ): Operand => ( {
	source: typeOf( node ) === 'slot' ? 'slot' : 'field',
	name: textAt( node, 'id' ),
} );

/**
 * A comparison to start with.
 *
 * @param document
 */
export function newCondition( document: JsonObject ): JsonObject {
	const node = nodesForRules( document ).find( ( one ) =>
		takesInput( typeOf( one ) )
	);

	return printCondition(
		startOf(
			node ? operandOf( node ) : { source: 'host', name: 'quantity' },
			node
		)
	);
}

function startOf( operand: Operand, node: JsonObject | undefined ): Condition {
	const { kind, operators } = comparisonOf( operand, node );
	return withOperator(
		operand,
		operators[ 0 ] ?? 'eq',
		firstLiteral( kind )
	);
}

function withOperator(
	operand: Operand,
	operator: string,
	literal: Json
): Condition {
	if ( ! isComparison( operator ) ) {
		return {
			operator: operator === 'isUnset' ? 'isUnset' : 'isSet',
			operand,
		};
	}

	if ( operator === 'in' ) {
		return {
			operator,
			operand,
			literal: Array.isArray( literal )
				? literal
				: [ literal ].filter( ( one ) => one !== '' && one !== 0 ),
		};
	}

	return {
		operator,
		operand,
		literal: Array.isArray( literal ) ? ( literal[ 0 ] ?? '' ) : literal,
	};
}

type Attributes = Map< string, ProductAttribute >;

/** The attributes, by slug, of the products that the definition names as targets. */
function useTargetAttributes(): Attributes {
	const { document, catalog } = useEditor();

	return new Map(
		objectsAt( objectAt( document, 'targets' ), 'include' )
			.flatMap(
				( target ) =>
					catalog.product( numberAt( target, 'productId' ) ?? 0 )
						?.attributes ?? []
			)
			.filter( ( { variation } ) => variation )
			.map( ( one ) => [ one.slug ?? one.name, one ] as const )
	);
}

interface ConditionProps extends PartProps {
	/** Undefined for the only condition of a rule. */
	onRemove?: ( () => void ) | undefined;
}

/**
 * When a rule applies.
 *
 * @param props
 */
export function ConditionEditor( props: ConditionProps ) {
	const { value, onChange, path, onRemove } = props;
	const { document, words } = useEditor();
	const condition = readCondition( value );

	if ( ! condition ) {
		return <Foreign { ...props } />;
	}

	if ( 'parts' in condition ) {
		return (
			<Group
				{ ...props }
				operator={ condition.operator }
				parts={ condition.parts }
			/>
		);
	}

	if ( 'part' in condition ) {
		return (
			<fieldset className="cwchoice-group">
				<legend className="screen-reader-text">
					{ words.condition( value ) }
				</legend>
				<div className="cwchoice-group__head">
					<strong>{ __( 'Not', 'casoware-custom-choices' ) }</strong>
					<Button
						variant="tertiary"
						size="small"
						onClick={ () => onChange( condition.part ) }
					>
						{ __( 'Remove “not”', 'casoware-custom-choices' ) }
					</Button>
					<Remove onClick={ onRemove } />
				</div>
				<ConditionEditor
					value={ condition.part }
					path={ `${ path }/not` }
					onChange={ ( part, typing ) =>
						onChange( { not: part }, typing )
					}
				/>
			</fieldset>
		);
	}

	return (
		<fieldset className="cwchoice-condition">
			<legend className="screen-reader-text">
				{ words.condition( value ) }
			</legend>
			<Comparison { ...props } condition={ condition } />
			<span className="cwchoice-condition__buttons">
				<Button
					variant="tertiary"
					size="small"
					onClick={ () => onChange( { not: value } ) }
				>
					{ __( 'Not', 'casoware-custom-choices' ) }
				</Button>
				<Button
					variant="tertiary"
					size="small"
					onClick={ () =>
						onChange( { all: [ value, newCondition( document ) ] } )
					}
				>
					{ __( 'And / or', 'casoware-custom-choices' ) }
				</Button>
				<Remove onClick={ onRemove } />
			</span>
		</fieldset>
	);
}

const Remove = ( { onClick }: { onClick: ( () => void ) | undefined } ) =>
	onClick ? (
		<Button
			icon="trash"
			size="small"
			isDestructive
			label={ __( 'Delete the condition', 'casoware-custom-choices' ) }
			onClick={ onClick }
		/>
	) : null;

const Foreign = ( { value, onChange, onRemove }: ConditionProps ) => (
	<div className="cwchoice-condition cwchoice-foreign">
		<p>
			{ canSplit( value )
				? __(
						'Several conditions in one. Split them to edit them; the meaning stays.',
						'casoware-custom-choices'
					)
				: __(
						'This screen does not know this condition. It stays as it is.',
						'casoware-custom-choices'
					) }
		</p>
		<code>{ JSON.stringify( value ) }</code>
		{ canSplit( value ) && (
			<Button
				variant="secondary"
				size="compact"
				onClick={ () => onChange( splitCondition( value ) ) }
			>
				{ __( 'Split', 'casoware-custom-choices' ) }
			</Button>
		) }
		<Remove onClick={ onRemove } />
	</div>
);

function Group( {
	value,
	operator,
	parts,
	onChange,
	path,
	onRemove,
}: ConditionProps & { operator: 'all' | 'any'; parts: JsonObject[] } ) {
	const { document } = useEditor();
	const write = ( next: JsonObject[], typing?: string ) =>
		onChange( { [ operator ]: next }, typing );
	const remove = ( index: number ) => {
		const left = withItem( parts, index, undefined );
		const [ only ] = left;

		if ( left.length === 1 && only ) {
			onChange( only );
		} else if ( left.length > 0 ) {
			write( left );
		} else {
			onRemove?.();
		}
	};

	return (
		<fieldset className="cwchoice-group">
			<legend className="screen-reader-text">
				{ __( 'Group of conditions', 'casoware-custom-choices' ) }
			</legend>
			<div className="cwchoice-group__head">
				<SelectField
					label={ __(
						'How they combine',
						'casoware-custom-choices'
					) }
					hideLabel
					value={ operator }
					options={ {
						all: __(
							'All of these are true',
							'casoware-custom-choices'
						),
						any: __(
							'One of these is true',
							'casoware-custom-choices'
						),
					} }
					onChange={ ( next ) => onChange( { [ next ]: parts } ) }
				/>
				<Button
					variant="tertiary"
					size="small"
					onClick={ () => onChange( { not: value } ) }
				>
					{ __( 'Not', 'casoware-custom-choices' ) }
				</Button>
				<Remove onClick={ onRemove } />
			</div>
			{ parts.map( ( part, index ) => (
				<ConditionEditor
					key={ index }
					value={ part }
					path={ `${ path }/${ operator }/${ index }` }
					onChange={ ( next, typing ) =>
						write( withItem( parts, index, next ), typing )
					}
					onRemove={
						parts.length > 1 || onRemove
							? () => remove( index )
							: undefined
					}
				/>
			) ) }
			<div>
				<Button
					variant="secondary"
					size="compact"
					onClick={ () =>
						write( [ ...parts, newCondition( document ) ] )
					}
				>
					{ __( 'Add a condition', 'casoware-custom-choices' ) }
				</Button>
			</div>
		</fieldset>
	);
}

type Simple = Exclude< Condition, { operator: 'all' | 'any' | 'not' } >;
type Test = Extract< Condition, { operand: Operand } >;

function Comparison( {
	condition,
	onChange,
	path,
}: ConditionProps & { condition: Simple } ) {
	const { document, words } = useEditor();
	const write = ( next: Condition, typing?: string ) =>
		onChange( printCondition( next ), typing );
	const operand = 'operand' in condition ? condition.operand : null;
	const attributes = useTargetAttributes();

	return (
		<>
			<SelectField
				label={ __( 'What is compared', 'casoware-custom-choices' ) }
				hideLabel
				value={ operand ? keyOf( operand, attributes ) : TODAY }
				options={ operands( document, attributes ) }
				onChange={ ( key ) => {
					if ( key === TODAY ) {
						const day = today();
						write( { operator: 'between', from: day, to: day } );
						return;
					}

					const at = key.indexOf( ':' );
					const next = {
						source: key.slice( 0, at ) as OperandSource,
						name: key.slice( at + 1 ),
					};
					write( startOf( next, words.find( next.name ) ) );
				} }
			/>
			{ operand?.source === 'attribute' &&
				! attributes.has( operand.name ) && (
					<TextField
						label={ __(
							'Name of the attribute, such as pa_color',
							'casoware-custom-choices'
						) }
						value={ operand.name }
						onChange={ ( name ) =>
							write(
								{
									...condition,
									operand: { source: 'attribute', name },
								} as Test,
								`${ path }/attribute`
							)
						}
					/>
				) }
			{ condition.operator === 'between' ? (
				<Days condition={ condition } onChange={ write } />
			) : (
				<TestFields
					condition={ condition }
					node={ words.find( condition.operand.name ) }
					attribute={
						condition.operand.source === 'attribute'
							? attributes.get( condition.operand.name )
							: undefined
					}
					path={ path }
					onChange={ write }
				/>
			) }
		</>
	);
}

/** As an input for a date has it. */
function today(): string {
	const now = new Date();
	return [ now.getFullYear(), now.getMonth() + 1, now.getDate() ]
		.map( ( part ) => String( part ).padStart( 2, '0' ) )
		.join( '-' );
}

function TestFields( {
	condition,
	node,
	attribute,
	path,
	onChange,
}: {
	condition: Test;
	node: JsonObject | undefined;
	attribute: ProductAttribute | undefined;
	path: string;
	onChange: ( next: Condition, typing?: string ) => void;
} ) {
	const { operator, operand } = condition;
	const { kind, operators } = comparisonOf( operand, node );
	const labels = operatorLabels();
	const shown = operators.includes( operator )
		? operators
		: [ operator, ...operators ];

	return (
		<>
			<SelectField
				label={ __( 'Comparison', 'casoware-custom-choices' ) }
				hideLabel
				value={ operator }
				options={ Object.fromEntries(
					shown.map( ( one ) => [ one, labels[ one ] ?? one ] )
				) }
				onChange={ ( next ) =>
					onChange(
						withOperator(
							operand,
							next,
							'literal' in condition
								? condition.literal
								: firstLiteral( kind )
						)
					)
				}
			/>
			{ 'literal' in condition && (
				<Literal
					kind={ kind }
					operand={ operand }
					node={ node }
					attribute={ attribute }
					value={ condition.literal }
					isList={ operator === 'in' }
					onChange={ ( next, isTyping ) =>
						onChange(
							{ ...condition, literal: next },
							isTyping ? path : undefined
						)
					}
				/>
			) }
		</>
	);
}

const Days = ( {
	condition,
	onChange,
}: {
	condition: Extract< Condition, { operator: 'between' } >;
	onChange: ( next: Condition ) => void;
} ) => {
	const id = useId();
	const labels = {
		from: __( 'From', 'casoware-custom-choices' ),
		to: __( 'Until', 'casoware-custom-choices' ),
	};

	return (
		<>
			{ ( [ 'from', 'to' ] as const ).map( ( key ) => (
				<span key={ key } className="cwchoice-day">
					<label htmlFor={ `${ id }-${ key }` }>
						{ labels[ key ] }
					</label>
					<input
						id={ `${ id }-${ key }` }
						type="date"
						value={ condition[ key ] }
						onChange={ ( { target } ) =>
							onChange( { ...condition, [ key ]: target.value } )
						}
					/>
				</span>
			) ) }
		</>
	);
};

/**
 * How an operand is called in the list. All attributes that no target has share one entry.
 *
 * @param operand
 * @param operand.source
 * @param operand.name
 * @param attributes     Of the targets.
 */
const keyOf = ( { source, name }: Operand, attributes: Attributes ) =>
	source === 'attribute' && ! attributes.has( name )
		? ATTRIBUTE
		: `${ source }:${ name }`;

function operands(
	document: JsonObject,
	attributes: Attributes
): OptionGroup[] {
	const nodes = nodesForRules( document ).filter( ( node ) =>
		takesInput( typeOf( node ) )
	);
	const host = hostLabels();

	return [
		{
			label: __( 'Choices', 'casoware-custom-choices' ),
			options: Object.fromEntries(
				nodes.map( ( node ) => {
					const { source, name } = operandOf( node );
					return [ `${ source }:${ name }`, nodeLabel( node ) ];
				} )
			),
		},
		{
			label: __( 'Number of chosen products', 'casoware-custom-choices' ),
			options: Object.fromEntries(
				nodes
					.filter( ( node ) => typeOf( node ) === 'slot' )
					.map( ( node ) => [
						`count:${ textAt( node, 'id' ) }`,
						nodeLabel( node ),
					] )
			),
		},
		{
			label: __( 'Main product', 'casoware-custom-choices' ),
			options: Object.fromEntries( [
				...Object.entries( host ).map( ( [ name, label ] ) => [
					`host:${ name }`,
					label,
				] ),
				...[ ...attributes ].map( ( [ slug, { name } ] ) => [
					ATTRIBUTE + slug,
					name,
				] ),
				[
					ATTRIBUTE,
					__( 'Another attribute', 'casoware-custom-choices' ),
				],
			] ),
		},
		{
			label: __( 'Other', 'casoware-custom-choices' ),
			options: {
				'customer:role': __(
					'Customer role',
					'casoware-custom-choices'
				),
				[ TODAY ]: __( 'Today', 'casoware-custom-choices' ),
			},
		},
	].filter( ( { options } ) => Object.keys( options ).length > 0 );
}
