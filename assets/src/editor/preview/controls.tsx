import { __, sprintf } from '@wordpress/i18n';
import { money } from '../model/amounts';
import type { Json } from '../model/json';
import { Checks } from '../parts/checks';
import {
	CheckField,
	DecimalField,
	IntegerField,
	SelectField,
	TextField,
} from '../parts/fields';
import { moneyFormat } from '../settings';
import {
	type Choice,
	firstChoice,
	type FormControl,
	type Offered,
	type Tried,
} from './trial';

interface ControlProps {
	control: FormControl;
	/** What is sent for it now. */
	selection: Tried;
	onAnswer: ( control: FormControl, answer: Json ) => void;
	onChoices: ( path: string, choices: Choice[] ) => void;
	onAttributes: (
		path: string,
		attributes: Record< string, string >
	) => void;
}

const priced = ( label: string, products: Offered[] ) =>
	[
		label,
		...products
			.filter( ( { unitAmount } ) => unitAmount )
			.map(
				( { unitAmount } ) =>
					`+ ${ money( unitAmount ?? 0, moneyFormat ) }`
			),
	].join( ' ' );

const sumOf = ( products: Offered[] ) =>
	products.reduce(
		( sum, { unitAmount, count = 1 } ) => sum + ( unitAmount ?? 0 ) * count,
		0
	);

/**
 * Options as the shopper reads them: as soon as one of them costs something, each says what it costs, or how much more
 * or less than the one that amounts are relative to.
 *
 * @param control            A question.
 * @param control.options
 * @param control.relativeTo
 */
function optionTexts( { options = [], relativeTo }: FormControl ) {
	const costs = ( { unitAmount }: Offered ) => unitAmount !== 0;
	const hasPrices = options.some( ( { products } ) =>
		products.some( ( { unitAmount } ) => unitAmount )
	);

	const reference = options.find( ( { id } ) => id === relativeTo );

	if ( hasPrices && reference ) {
		const base = sumOf( reference.products );

		return options.map( ( { label, products } ) => {
			if ( products.some( ( { unitAmount } ) => unitAmount === null ) ) {
				return label;
			}

			const more = sumOf( products ) - base;
			return `${ label } ${ more < 0 ? '-' : '+' } ${ money(
				Math.abs( more ),
				moneyFormat
			) }`;
		} );
	}

	return options.map( ( { label, products } ) =>
		hasPrices && ! products.some( costs )
			? `${ label } + ${ money( 0, moneyFormat ) }`
			: priced( label, products )
	);
}

/**
 * A product with its price, and with the one that it has alone when that is higher.
 *
 * @param product Of a slot.
 */
function offerText( product: Offered ): string {
	const { aloneAmount, unitAmount, name } = product;
	const text =
		unitAmount === 0
			? sprintf(
					/* translators: %s: product. */
					__( '%s, included', 'casoware-custom-choices' ),
					name
				)
			: priced( name, [ product ] );

	return aloneAmount && unitAmount !== null && aloneAmount > unitAmount
		? sprintf(
				/* translators: 1: product with its price, 2: its price when it is bought alone. */
				__( '%1$s instead of %2$s', 'casoware-custom-choices' ),
				text,
				money( aloneAmount, moneyFormat )
			)
		: text;
}

const keyOf = ( {
	productId,
	variationId,
}: Pick< Choice, 'productId' > & {
	variationId?: number | null | undefined;
} ) =>
	variationId ? `${ productId }:${ variationId }` : String( productId );

/**
 * The choice whose questions a control belongs to.
 *
 * @param path
 * @param choices
 */
export const ownerOf = ( path: string, choices: Choice[] ) =>
	choices.find( ( choice ) => path.startsWith( `${ choice.path }/` ) );

/**
 * One control of the form, in the look of this screen.
 *
 * @param props
 */
export function PreviewControl( props: ControlProps ) {
	const { control, selection } = props;

	if ( ! control.visible ) {
		return null;
	}

	if ( control.kind === 'display' ) {
		return (
			<p className="cwchoice-preview__text">
				{ control.label ||
					( control.content ?? '' ).replace( /<[^>]*>/g, ' ' ) }
			</p>
		);
	}

	const owner = ownerOf( control.path, selection.choices );
	const now = owner
		? owner.answers?.[ control.node ]
		: selection.answers[ control.node ];

	return (
		<fieldset
			className="cwchoice-preview__control"
			disabled={ control.enabled === false }
		>
			{ control.products && control.kind !== 'field' ? (
				<Slot { ...props } />
			) : (
				<Answer { ...props } now={ now } />
			) }
			{ control.reason && (
				<p className="cwchoice-preview__reason">{ control.reason }</p>
			) }
		</fieldset>
	);
}

const labelOf = ( { label = '', required, fill, filled }: FormControl ) => {
	const name = required ? `${ label } *` : label;

	return fill
		? sprintf(
				/* translators: 1: label of a box, 2: items in it, 3: items that it takes, such as 6 or 4–6. */
				__( '%1$s (%2$d of %3$s)', 'casoware-custom-choices' ),
				name,
				filled ?? 0,
				fill.min === fill.max || fill.min === 0
					? String( fill.max )
					: `${ fill.min }–${ fill.max }`
			)
		: name;
};

function Answer( {
	control,
	now,
	onAnswer,
	...others
}: ControlProps & { now: Json | undefined } ) {
	const { path, options, type } = control;
	const label = labelOf( control );
	const common = { label, path, tip: control.help || undefined };
	const write = ( answer: Json ) => onAnswer( control, answer );
	const chosen = Array.isArray( now ) ? now : [ now ];
	const texts = optionTexts( control );
	const asks = options
		? options
				.filter( ( { id } ) => chosen.includes( id ) )
				.flatMap( ( { products } ) => products )
		: ( now !== undefined && now !== false && control.products ) || [];
	const questions = (
		<Attributes { ...others } control={ control } products={ asks } />
	);

	if ( options && control.multiple ) {
		return (
			<>
				<Checks
					label={ label }
					path={ path }
					items={ options.map( ( option, index ) => ( {
						key: option.id,
						text: texts[ index ] ?? option.label,
						isDisabled: ! option.enabled,
						reason: option.reason,
					} ) ) }
					chosen={ chosen }
					onChange={ write }
				/>
				{ questions }
			</>
		);
	}

	if ( options ) {
		return (
			<>
				<SelectField
					{ ...common }
					value={ typeof now === 'string' ? now : '' }
					empty={ __( 'No choice', 'casoware-custom-choices' ) }
					options={ options
						.map( ( option, index ) => ( {
							...option,
							text: texts[ index ] ?? option.label,
						} ) )
						.filter( ( { enabled, id } ) => enabled || id === now )
						.map( ( { id, text } ) => [ id, text ] as const ) }
					onChange={ ( next ) => write( next || null ) }
				/>
				{ questions }
			</>
		);
	}

	const withPrice = priced( label, control.products ?? [] );

	if ( type === 'toggle' ) {
		return (
			<>
				<CheckField
					{ ...common }
					label={ withPrice }
					value={ now === true }
					onChange={ write }
				/>
				{ questions }
			</>
		);
	}

	return (
		<>
			{ type === 'number' || type === 'amount' ? (
				<DecimalField
					{ ...common }
					label={ withPrice }
					value={ typeof now === 'string' ? now : undefined }
					onChange={ ( next ) => write( next ?? null ) }
				/>
			) : (
				<TextField
					{ ...common }
					label={ withPrice }
					value={ typeof now === 'string' ? now : '' }
					lines={ type === 'textarea' ? 3 : 1 }
					onChange={ ( next ) => write( next || null ) }
				/>
			) }
			{ questions }
		</>
	);
}

/**
 * Attributes of the products that an answer adds.
 *
 * @param props
 * @param props.control
 * @param props.selection
 * @param props.products
 * @param props.onAttributes
 */
const Attributes = ( {
	control,
	selection,
	products,
	onAttributes,
}: Pick< ControlProps, 'control' | 'selection' | 'onAttributes' > & {
	products: Offered[];
} ) => {
	const at = control.path.includes( '/' )
		? control.path.slice( 0, control.path.lastIndexOf( '/' ) + 1 )
		: '';

	return (
		<>
			{ products.map( ( product ) => {
				const path = at + ( product.role ?? '' );
				return (
					<Axes
						key={ path }
						product={ product }
						value={ selection.bindingAttributes[ path ] ?? {} }
						onChange={ ( next ) => onAttributes( path, next ) }
					/>
				);
			} ) }
		</>
	);
};

const Axes = ( {
	product,
	value,
	onChange,
}: {
	product: Offered;
	value: Record< string, string >;
	onChange: ( value: Record< string, string > ) => void;
} ) => (
	<>
		{ Object.entries( product.ask ).map( ( [ axis, values ] ) => (
			<SelectField
				key={ axis }
				label={ `${ product.name }: ${ axis.replace( /^pa_/, '' ) }` }
				value={ value[ axis ] ?? '' }
				empty={ __( 'Choose…', 'casoware-custom-choices' ) }
				options={ values.map( ( one ) => [ one, one ] as const ) }
				onChange={ ( next ) => {
					const others = Object.entries( value ).filter(
						( [ name ] ) => name !== axis
					);
					onChange( {
						...Object.fromEntries( others ),
						...( next ? { [ axis ]: next } : {} ),
					} );
				} }
			/>
		) ) }
	</>
);

function Slot( { control, selection, onChoices }: ControlProps ) {
	const { path, products = [], units, multiple = false } = control;
	const chosen = selection.choices.filter(
		( choice ) =>
			choice.path === path || choice.path.startsWith( `${ path }/` )
	);
	const change = ( choice: Choice, next: Partial< Choice > ) =>
		onChoices(
			path,
			chosen.map( ( one ) =>
				one === choice ? { ...choice, ...next } : one
			)
		);

	return (
		<>
			{ multiple ? (
				<Checks
					label={ labelOf( control ) }
					path={ path }
					items={ products.map( ( product ) => ( {
						key: keyOf( product ),
						text: offerText( product ),
						isDisabled: product.enabled === false,
						reason: product.reason,
					} ) ) }
					chosen={ chosen.map( keyOf ) }
					onChange={ ( keys ) =>
						onChoices(
							path,
							products
								.filter( ( one ) =>
									keys.includes( keyOf( one ) )
								)
								.map(
									( product ) =>
										chosen.find(
											( one ) =>
												keyOf( one ) ===
												keyOf( product )
										) ?? firstChoice( control, product )
								)
						)
					}
				/>
			) : (
				<SelectField
					label={ labelOf( control ) }
					path={ path }
					tip={ control.help || undefined }
					value={ chosen[ 0 ] ? keyOf( chosen[ 0 ] ) : '' }
					empty={ __( 'No choice', 'casoware-custom-choices' ) }
					options={ products
						.filter( ( { enabled = true } ) => enabled )
						.map(
							( product ) =>
								[
									keyOf( product ),
									offerText( product ),
								] as const
						) }
					onChange={ ( key ) => {
						const product = products.find(
							( one ) => keyOf( one ) === key
						);
						onChoices(
							path,
							product ? [ firstChoice( control, product ) ] : []
						);
					} }
				/>
			) }
			{ chosen.map( ( choice ) => {
				const product = products.find(
					( one ) => keyOf( one ) === keyOf( choice )
				);
				return (
					<div key={ choice.path } className="cwchoice-row">
						{ units && units.min !== units.max && (
							<IntegerField
								label={ sprintf(
									/* translators: %s: product. */
									__(
										'Units of %s',
										'casoware-custom-choices'
									),
									product?.name ?? ''
								) }
								value={ choice.units }
								onChange={ ( next ) =>
									next && change( choice, { units: next } )
								}
							/>
						) }
						{ control.link === 'shopper' &&
							product &&
							product.aloneAmount !== null && (
								<CheckField
									label={ __(
										'Add as an item of its own',
										'casoware-custom-choices'
									) }
									value={ choice.independent ?? false }
									onChange={ ( independent ) =>
										change( choice, { independent } )
									}
								/>
							) }
						{ product && (
							<Axes
								product={ product }
								value={ choice.attributes ?? {} }
								onChange={ ( attributes ) =>
									change( choice, { attributes } )
								}
							/>
						) }
					</div>
				);
			} ) }
		</>
	);
}
