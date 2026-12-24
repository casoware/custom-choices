import { Button, Spinner } from '@wordpress/components';
import { useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	isObject,
	type Json,
	type JsonObject,
	numberAt,
	objectAt,
	objectsAt,
	printJson,
	textAt,
} from '../model/json';
import { useOpenAttributes, useValues } from '../node/attributes';
import { AnchorContext, Anchors } from '../parts/anchors';
import { useCatalog, useEditor, useOnChange } from '../parts/context';
import { Errors, IntegerField, SelectField } from '../parts/fields';
import { ProductButton, ProductName } from '../parts/products';
import type { ProductAttribute } from '../session/attributes';
import type { Product } from '../session/catalog';
import { settings } from '../settings';
import { ownerOf, PreviewControl } from './controls';
import { StaffDetails } from './staff';
import {
	type Choice,
	exampleOf,
	type FormControl,
	newTrial,
	selectionOf,
	type Trial,
	trialOf,
	withoutAnswers,
} from './trial';
import { type PreviewAnswer, usePreview } from './use-preview';

interface Host {
	hostId: number;
	variationId?: number;
	attributes: Record< string, string >;
	quantity: number;
}

/**
 * The product that the preview starts with: the one of the example, or the first target.
 *
 * @param document
 */
function firstHost( document: JsonObject ): Host {
	const [ target ] = objectsAt(
		objectAt( document, 'targets' ),
		'include'
	).filter( ( one ) => one.productId !== undefined );
	const source = isObject( document.example ) ? document.example : null;
	const variationId = numberAt( source ?? target, 'variationId' );

	return {
		hostId:
			numberAt( source ?? target, source ? 'hostId' : 'productId' ) ?? 0,
		...( variationId ? { variationId } : {} ),
		attributes: objectAt( source ?? {}, 'attributes' ) as Record<
			string,
			string
		>,
		quantity: numberAt( source ?? {}, 'quantity' ) ?? 1,
	};
}

/**
 * The draft as a form that works, with the price of a shopper and what staff wants to know. Nothing is stored.
 *
 * @param props
 * @param props.definitionKey Empty while the definition is not stored.
 */
export function Preview( { definitionKey }: { definitionKey: string } ) {
	const { document, edit, announce } = useEditor();
	const [ picked, setHost ] = useState< Host | null >( null );
	const start = firstHost( document );
	const chosen = picked ?? start;
	const settled = useSettled( chosen );
	const host = {
		...chosen,
		attributes: { ...settled, ...chosen.attributes },
	};
	const [ role, setRole ] = useState( '' );
	const [ trial, setTrial ] = useState< Trial >( () =>
		isObject( document.example ) ? trialOf( document.example ) : newTrial()
	);
	const [ anchors ] = useState( () => new Anchors() );
	const seen = useRef( new Set< string >() );
	const present = new Set(
		objectsAt( document, 'nodes' ).map( ( node ) => textAt( node, 'id' ) )
	);
	present.forEach( ( id ) => seen.current.add( id ) );
	const selection = selectionOf(
		trial,
		document,
		( id ) => seen.current.has( id ) && ! present.has( id )
	);
	const { answer, error, isBusy } = usePreview(
		definitionKey,
		document,
		host.hostId > 0 && settled
			? {
					hostId: host.hostId,
					...( host.variationId
						? { variationId: host.variationId }
						: {} ),
					attributes: host.attributes,
					quantity: host.quantity,
					role,
					selection: printJson( selection as unknown as JsonObject ),
				}
			: null,
		( next: PreviewAnswer ) => {
			anchors.show( next.issues );
			const refused = next.issues
				.filter( ( { error: code } ) => code === 'inactive_answer' )
				.map( ( { path } ) => path );

			if ( refused.length > 0 ) {
				setTrial( ( now ) => withoutAnswers( now, refused ) );
			}
		}
	);
	const write = ( control: FormControl, value: Json ) =>
		setTrial( ( now ) => {
			const owner = ownerOf( control.path, now.choices );
			return owner
				? {
						...now,
						choices: now.choices.map( ( choice ) =>
							choice === owner
								? {
										...choice,
										answers: withAnswer(
											choice.answers,
											control.node,
											value
										),
									}
								: choice
						),
					}
				: {
						...now,
						answers: { ...now.answers, [ control.node ]: value },
					};
		} );
	const choose = ( path: string, choices: Choice[] ) =>
		setTrial( ( now ) => ( {
			...now,
			choices: [
				...now.choices.filter(
					( choice ) =>
						choice.path !== path &&
						! choice.path.startsWith( `${ path }/` )
				),
				...choices,
			],
		} ) );

	return (
		<AnchorContext.Provider value={ anchors }>
			<section
				className="cwchoice-preview"
				aria-label={ __( 'Preview', 'casoware-custom-choices' ) }
			>
				<div className="cwchoice-panel__head">
					<h2>
						{ __( 'Preview', 'casoware-custom-choices' ) }
						{ isBusy && <Spinner /> }
					</h2>
					<Button
						variant="tertiary"
						size="small"
						onClick={ () => setTrial( newTrial() ) }
					>
						{ __( 'Start again', 'casoware-custom-choices' ) }
					</Button>
				</div>
				<HostFields host={ chosen } onChange={ setHost } />
				<div className="cwchoice-row">
					<IntegerField
						label={ __( 'Quantity', 'casoware-custom-choices' ) }
						value={ host.quantity }
						onChange={ ( quantity ) =>
							quantity && setHost( { ...chosen, quantity } )
						}
					/>
					<SelectField
						label={ __( 'Customer', 'casoware-custom-choices' ) }
						value={ role }
						empty={ __( 'Guest', 'casoware-custom-choices' ) }
						options={ Object.fromEntries(
							settings.roles.map( ( { slug, name } ) => [
								slug,
								name,
							] )
						) }
						onChange={ setRole }
					/>
				</div>
				{ ! definitionKey && (
					<p>
						{ __(
							'The preview starts when the first change is saved.',
							'casoware-custom-choices'
						) }
					</p>
				) }
				<Errors
					id="cwchoice-preview-error"
					messages={ error ? [ error ] : [] }
				/>
				{ answer && host.hostId > 0 && (
					<>
						{ ! answer.staff.reaches && (
							<p className="cwchoice-preview__reason">
								{ __(
									'The definition does not apply to this product. It is shown all the same.',
									'casoware-custom-choices'
								) }
							</p>
						) }
						<div className="cwchoice-preview__form">
							{ answer.form.map( ( control ) => (
								<PreviewControl
									key={ control.path }
									control={ control }
									selection={ selection }
									onAnswer={ write }
									onChoices={ choose }
									onAttributes={ ( path, attributes ) =>
										setTrial( ( now ) => ( {
											...now,
											bindingAttributes: {
												...now.bindingAttributes,
												[ path ]: attributes,
											},
										} ) )
									}
								/>
							) ) }
						</div>
						<Summary answer={ answer } />
						{ answer.valid && (
							<Button
								variant="secondary"
								size="compact"
								onClick={ () => {
									edit( ( now ) => ( {
										...now,
										example: exampleOf(
											now,
											selection,
											host
										),
									} ) );
									announce(
										__(
											'The example is saved.',
											'casoware-custom-choices'
										)
									);
								} }
							>
								{ __(
									'Save as the example',
									'casoware-custom-choices'
								) }
							</Button>
						) }
						<StaffDetails staff={ answer.staff } />
					</>
				) }
			</section>
		</AnchorContext.Provider>
	);
}

function withAnswer(
	answers: Record< string, Json > = {},
	id: string,
	value: Json
): Record< string, Json > {
	const others = Object.entries( answers ).filter(
		( [ name ] ) => name !== id
	);
	return Object.fromEntries(
		value === null ? others : [ ...others, [ id, value ] ]
	);
}

function Summary( { answer }: { answer: PreviewAnswer } ) {
	const { summary, issues, form } = answer;
	// The others are shown at their control.
	const loose = issues.filter(
		( { path } ) =>
			! form.some(
				( control ) =>
					control.visible &&
					( path === control.path ||
						path.startsWith( `${ control.path }/` ) )
			)
	);

	return (
		<div className="cwchoice-preview__summary" role="status">
			{ summary && (
				<table className="cwchoice-prices">
					<tbody>
						{ summary.lines.map( ( line ) => (
							<tr key={ line.path }>
								<td>
									{ line.units } ×{ ' ' }
									{ line.label && line.label !== line.name
										? `${ line.label }: ${ line.name }`
										: line.name }
									{ line.notes.map( ( note ) => (
										<small key={ note }>{ note }</small>
									) ) }
								</td>
								<td>{ line.price }</td>
							</tr>
						) ) }
					</tbody>
					<tfoot>
						<tr>
							<th scope="row">
								{ __( 'Total', 'casoware-custom-choices' ) }
							</th>
							<td>
								{ summary.total } { summary.suffix }
							</td>
						</tr>
					</tfoot>
				</table>
			) }
			{ ! answer.valid && loose.length === 0 && (
				<p>{ __( 'Not complete yet.', 'casoware-custom-choices' ) }</p>
			) }
			<Errors
				id="cwchoice-preview-issues"
				messages={ [
					...new Set( loose.map( ( { message } ) => message ) ),
				] }
			/>
		</div>
	);
}

function HostFields( {
	host,
	onChange,
}: {
	host: Host;
	onChange: ( host: Host ) => void;
} ) {
	const catalog = useCatalog();
	const product = catalog.product( host.hostId );
	const variations = useVariations(
		product?.type === 'variable' ? product : null
	);
	const first = variations[ 0 ]?.id;

	// A shopper chooses one, too, before there is a price.
	useOnChange( first ?? 0, () => {
		if ( first && ! host.variationId ) {
			onChange( { ...host, variationId: first } );
		}
	} );

	const open = useOpenAttributes( {
		productId: host.hostId,
		variationId: host.variationId,
	} );

	return (
		<>
			<div className="cwchoice-binding__head">
				{ host.hostId > 0 && <ProductName id={ host.hostId } /> }
				<ProductButton
					label={
						host.hostId > 0
							? __( 'Another product', 'casoware-custom-choices' )
							: __(
									'Choose a product',
									'casoware-custom-choices'
								)
					}
					allowsParents
					onPick={ ( { productId, variationId } ) =>
						onChange( {
							hostId: productId,
							...( variationId ? { variationId } : {} ),
							attributes: {},
							quantity: host.quantity,
						} )
					}
				/>
			</div>
			<div className="cwchoice-row">
				{ variations.length > 0 && (
					<SelectField
						label={ __( 'Variation', 'casoware-custom-choices' ) }
						value={ String( host.variationId ?? '' ) }
						options={ Object.fromEntries(
							variations.map( ( one ) => [ one.id, one.name ] )
						) }
						onChange={ ( id ) =>
							onChange( {
								...host,
								variationId: Number( id ),
								attributes: {},
							} )
						}
					/>
				) }
				{ open.map( ( attribute ) => (
					<HostAttribute
						key={ attribute.axis }
						attribute={ attribute }
						host={ host }
						onChange={ onChange }
					/>
				) ) }
			</div>
		</>
	);
}

function HostAttribute( {
	attribute,
	host,
	onChange,
}: {
	attribute: ProductAttribute;
	host: Host;
	onChange: ( host: Host ) => void;
} ) {
	const { axis } = attribute;
	const values = useValues( attribute );

	return (
		<SelectField
			label={ attribute.name }
			value={ host.attributes[ axis ] ?? '' }
			options={ values }
			onChange={ ( value ) =>
				onChange( {
					...host,
					attributes: { ...host.attributes, [ axis ]: value },
				} )
			}
		/>
	);
}

/**
 * The values that the chosen variation has. A shopper sends them, too.
 *
 * @param host
 * @return Null until they are known.
 */
function useSettled( host: Host ): Record< string, string > | null {
	const catalog = useCatalog();
	const { variationId = 0 } = host;
	const variation = variationId > 0 ? catalog.product( variationId ) : null;
	const [ known, setKnown ] = useState( {
		of: 0,
		values: {} as Record< string, string >,
	} );

	useOnChange( variation?.id ?? 0, () => {
		if ( variation ) {
			void catalog
				.settledAttributes( variation )
				.then( ( values ) => setKnown( { of: variation.id, values } ) )
				.catch( () => undefined );
		}
	} );

	return known.of === variationId ? known.values : null;
}

/**
 * The first hundred variations. The search for a product finds the others.
 *
 * @param product Variable product.
 */
function useVariations( product: Product | null ): Product[] {
	const catalog = useCatalog();
	const [ found, setFound ] = useState< {
		of: number;
		items: Product[];
	} >( { of: 0, items: [] } );

	useOnChange( product?.id ?? 0, () => {
		if ( ! product ) {
			return;
		}

		const abort = new AbortController();
		void catalog
			.variations( product, 1, abort.signal, 100 )
			.then( ( { items } ) => setFound( { of: product.id, items } ) )
			.catch( () => undefined );
		return () => abort.abort();
	} );

	return useMemo(
		() => ( product && found.of === product.id ? found.items : [] ),
		[ product, found ]
	);
}
