import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import type { ReactNode } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	parseAmount,
	parseDecimal,
	parsePercent,
	printAmount,
	printDecimal,
	printPercent,
} from '../model/amounts';
import { moneyFormat } from '../settings';
import { useAnchor, useWrongText } from './anchors';

interface Common {
	label: string;
	/** Explains the field in a tooltip. */
	tip?: string | undefined;
	/** Of the value in the document, for its issues. */
	path?: string | undefined;
	/** What is wrong, in better words than the issues of the server, which it replaces. */
	problem?: string | undefined;
	/** For labels that the surroundings already say. */
	hideLabel?: boolean;
}

export const Tip = ( { text }: { text: string } ) => (
	<Button
		className="cwchoice-tip"
		icon="editor-help"
		size="small"
		label={ text }
		showTooltip
	/>
);

export function Errors( { id, messages }: { id: string; messages: string[] } ) {
	return messages.length > 0 ? (
		<div id={ id } className="cwchoice-errors">
			{ messages.map( ( message ) => (
				<p key={ message }>{ message }</p>
			) ) }
		</div>
	) : null;
}

/**
 * A label, its control and what is wrong with it.
 *
 * @param props
 * @param props.label
 * @param props.tip
 * @param props.path
 * @param props.problem
 * @param props.hideLabel
 * @param props.className
 * @param props.wrong     Said before the issues of the server.
 * @param props.children  Gets the attributes of the control.
 */
export function Field( {
	label,
	tip,
	path,
	problem,
	hideLabel = false,
	className = '',
	wrong = '',
	children,
}: Common & {
	className?: string;
	wrong?: string;
	children: ( attributes: {
		id: string;
		'aria-invalid'?: true;
		'aria-describedby'?: string;
	} ) => ReactNode;
} ) {
	const { id, issues } = useAnchor( path );
	const errors = `${ id }-errors`;
	const messages = [
		...( wrong ? [ wrong ] : [] ),
		...( problem
			? [ problem ]
			: new Set( issues.map( ( { message } ) => message ) ) ),
	];

	return (
		<div className={ `cwchoice-control ${ className }` }>
			<div
				className={
					hideLabel ? 'screen-reader-text' : 'cwchoice-control__label'
				}
			>
				<label htmlFor={ id }>{ label }</label>
				{ tip && ! hideLabel && <Tip text={ tip } /> }
			</div>
			{ children( {
				id,
				...( messages.length > 0
					? { 'aria-invalid': true, 'aria-describedby': errors }
					: {} ),
			} ) }
			<Errors id={ errors } messages={ messages } />
		</div>
	);
}

export function TextField( {
	value,
	onChange,
	lines = 1,
	placeholder,
	list,
	maxLength,
	focuses = false,
	...common
}: Common & {
	value: string;
	onChange: ( value: string ) => void;
	lines?: number;
	placeholder?: string | undefined;
	/** ID of a list with suggestions. */
	list?: string | undefined;
	maxLength?: number;
	/** Takes the focus when it appears. */
	focuses?: boolean;
} ) {
	const place = useRef< HTMLInputElement >( null );

	useEffect( () => {
		if ( focuses ) {
			place.current?.focus();
		}
	}, [ focuses ] );

	return (
		<Field { ...common }>
			{ ( attributes ) =>
				lines > 1 ? (
					<textarea
						{ ...attributes }
						rows={ lines }
						value={ value }
						onChange={ ( event ) => onChange( event.target.value ) }
					/>
				) : (
					<input
						{ ...attributes }
						ref={ place }
						type="text"
						value={ value }
						placeholder={ placeholder }
						list={ list }
						maxLength={ maxLength }
						onChange={ ( event ) => onChange( event.target.value ) }
					/>
				)
			}
		</Field>
	);
}

export function SelectField( {
	value,
	options,
	onChange,
	empty,
	...common
}: Common & {
	value: string;
	/** Labels by value, or groups of them. */
	options: Options | OptionGroup[];
	onChange: ( value: string ) => void;
	/** Label of no value. Without it, one is there only while the document has none. */
	empty?: string | undefined;
} ) {
	const groups = isGrouped( options ) ? options : [ { label: '', options } ];
	const isKnown = groups.some( ( group ) =>
		entriesOf( group.options ).some( ( [ key ] ) => key === value )
	);

	return (
		<Field { ...common }>
			{ ( attributes ) => (
				<select
					{ ...attributes }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					{ empty !== undefined && (
						<option value="">{ empty }</option>
					) }
					{ ! isKnown && ( value !== '' || empty === undefined ) && (
						<option value={ value }>
							{ value ||
								__( 'Choose…', 'casoware-custom-choices' ) }
						</option>
					) }
					{ groups.map( ( group ) => {
						const items = entriesOf( group.options ).map(
							( [ key, text ] ) => (
								<option key={ key } value={ key }>
									{ text }
								</option>
							)
						);
						return group.label ? (
							<optgroup key={ group.label } label={ group.label }>
								{ items }
							</optgroup>
						) : (
							items
						);
					} ) }
				</select>
			) }
		</Field>
	);
}

/** Labels by value. Pairs keep their order; an object puts values that are numbers first. */
type Options = Record< string, string > | readonly Pair[];
export type Pair = readonly [ value: string | number, label: string ];

const entriesOf = ( options: Options ) =>
	Array.isArray( options )
		? options.map( ( [ key, text ] ) => [ String( key ), text ] as const )
		: Object.entries( options );

const isGrouped = (
	options: Options | OptionGroup[]
): options is OptionGroup[] =>
	Array.isArray( options ) && options.some( ( one ) => 'label' in one );

export interface OptionGroup {
	label: string;
	options: Options;
}

export function CheckField( {
	label,
	tip,
	path,
	value,
	onChange,
}: Omit< Common, 'hideLabel' > & {
	value: boolean;
	onChange: ( value: boolean ) => void;
} ) {
	const { id, issues } = useAnchor( path );

	return (
		<div className="cwchoice-check">
			<label htmlFor={ id }>
				<input
					id={ id }
					type="checkbox"
					checked={ value }
					onChange={ ( event ) => onChange( event.target.checked ) }
				/>
				{ label }
			</label>
			{ tip && <Tip text={ tip } /> }
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</div>
	);
}

/**
 * A text field for something else than text. What cannot be read stays in the field with a message, and the document
 * keeps the value before.
 *
 * @param props
 * @param props.value    In the document.
 * @param props.print    Writes it.
 * @param props.parse    Reads the text, null when that is not possible.
 * @param props.onChange Gets undefined for an empty field.
 * @param props.example  Of what can be read.
 * @param props.before   Shown before the field.
 * @param props.after    Shown after the field.
 */
function ReadField< T >( {
	value,
	print,
	parse,
	onChange,
	example,
	before,
	after,
	...common
}: Common &
	Affixes & {
		value: T | undefined;
		print: ( value: T ) => string;
		parse: ( text: string ) => T | null;
		onChange: ( value: T | undefined ) => void;
		example: string;
	} ) {
	const [ draft, setDraft ] = useState< string | null >( null );
	const [ isWrong, setWrong ] = useState( false );
	const written = useRef( value );

	// Something else has changed the value, such as an undo.
	if ( written.current !== value ) {
		written.current = value;
		if ( draft !== null ) {
			setDraft( null );
			setWrong( false );
		}
	}

	const read = ( text: string ) =>
		text.trim() === '' ? undefined : parse( text );

	return (
		<Field
			{ ...common }
			className="cwchoice-control--short"
			wrong={
				isWrong
					? sprintf(
							/* translators: %s: something that can be entered. */
							__(
								'Not used. Enter something like %s.',
								'casoware-custom-choices'
							),
							example
						)
					: ''
			}
		>
			{ ( attributes ) => (
				<>
					<WrongText id={ attributes.id } isWrong={ isWrong } />
					<span className="cwchoice-affixed">
						{ before && <span aria-hidden="true">{ before }</span> }
						<input
							{ ...attributes }
							type="text"
							inputMode="decimal"
							autoComplete="off"
							value={
								draft ??
								( value === undefined ? '' : print( value ) )
							}
							onChange={ ( { target } ) => {
								const next = read( target.value );
								setDraft( target.value );

								if ( next !== null ) {
									setWrong( false );
									written.current = next;
									onChange( next );
								}
							} }
							onBlur={ () => {
								if ( draft !== null ) {
									const isBad = read( draft ) === null;
									setWrong( isBad );
									setDraft( isBad ? draft : null );
								}
							} }
						/>
						{ after && <span aria-hidden="true">{ after }</span> }
					</span>
				</>
			) }
		</Field>
	);
}

interface Affixes {
	before?: string | undefined;
	after?: string | undefined;
}

function WrongText( { id, isWrong }: { id: string; isWrong: boolean } ) {
	useWrongText( id, isWrong );
	return null;
}

type ValueField< T > = Common & {
	value: T | undefined;
	onChange: ( value: T | undefined ) => void;
};

export const IntegerField = ( {
	negative = false,
	after,
	...props
}: ValueField< number > & { negative?: boolean; after?: string } ) => (
	<ReadField
		{ ...props }
		after={ after }
		print={ String }
		parse={ ( text ) => {
			const number = Number( text.trim() );
			return /^-?[0-9]+$/.test( text.trim() ) &&
				Number.isSafeInteger( number ) &&
				( negative || number >= 0 )
				? number
				: null;
		} }
		example="10"
	/>
);

export const MoneyField = ( props: ValueField< number > ) => (
	<ReadField
		{ ...props }
		{ ...( moneyFormat.position.startsWith( 'right' )
			? { after: moneyFormat.symbol }
			: { before: moneyFormat.symbol } ) }
		print={ ( value ) => printAmount( value, moneyFormat ) }
		parse={ ( text ) => parseAmount( text, moneyFormat ) }
		example={ printAmount( 1250, moneyFormat ) }
	/>
);

export const PercentField = ( props: ValueField< number > ) => (
	<ReadField
		{ ...props }
		after="%"
		print={ ( value ) => printPercent( value, moneyFormat ) }
		parse={ ( text ) => {
			const bps = parsePercent( text, moneyFormat );
			return bps === null || bps > 1_000_000 ? null : bps;
		} }
		example={ printPercent( 1250, moneyFormat ) }
	/>
);

export const DecimalField = ( props: ValueField< string > ) => (
	<ReadField
		{ ...props }
		print={ ( value ) => printDecimal( value, moneyFormat ) }
		parse={ ( text ) => parseDecimal( text, moneyFormat ) }
		example={ printDecimal( '2.5', moneyFormat ) }
	/>
);
