import { Button } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { placementLabels, productTypeLabels, targetLabels } from '../labels';
import {
	type JsonObject,
	listAt,
	numberAt,
	objectAt,
	objectsAt,
	textAt,
	withItem,
	withMembers,
} from '../model/json';
import { targetText } from '../model/values';
import { listDefinitions, readDefinition } from '../session/api';
import type { Found, Term, TermKind } from '../session/catalog';
import { useAnchor } from '../parts/anchors';
import { Id, RemoveButton } from '../parts/buttons';
import { useCatalog, useEditor, useOnChange } from '../parts/context';
import { Errors, IntegerField, SelectField, Tip } from '../parts/fields';
import { Picker } from '../parts/picker';
import { ProductButton } from '../parts/products';
import { pageUrl } from '../settings';

type List = 'include' | 'exclude';

/** For which products the definition is, and how it gets along with others. */
export function TargetsPanel() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( 'targets' );
	const placement = useAnchor( 'placement' );

	return (
		<div className="cwchoice-panel">
			<div className="cwchoice-panel__head">
				<h2 id={ id } tabIndex={ -1 }>
					{ __( 'Where it applies', 'casoware-custom-choices' ) }
				</h2>
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<TargetList
				list="include"
				title={ __( 'For these products', 'casoware-custom-choices' ) }
			/>
			<TargetList
				list="exclude"
				title={ __( 'But never for', 'casoware-custom-choices' ) }
			/>
			<section className="cwchoice-section">
				<h3>
					{ __(
						'Together with other definitions',
						'casoware-custom-choices'
					) }
				</h3>
				<div className="cwchoice-row">
					<IntegerField
						label={ __( 'Priority', 'casoware-custom-choices' ) }
						tip={ __(
							'The choices of the lower number come first. Without a number it is 0.',
							'casoware-custom-choices'
						) }
						path="priority"
						negative
						value={ numberAt( document, 'priority' ) }
						onChange={ ( priority ) =>
							edit(
								( now ) => withMembers( now, { priority } ),
								'priority'
							)
						}
					/>
					<SelectField
						label={ __(
							'Place on the product page',
							'casoware-custom-choices'
						) }
						value={ textAt( document, 'placement' ) || 'form' }
						options={ placementLabels() }
						onChange={ ( next ) =>
							edit( ( now ) =>
								withMembers( now, {
									placement:
										next === 'form' ? undefined : next,
								} )
							)
						}
					/>
				</div>
				<Errors
					id={ `${ placement.id }-errors` }
					messages={ placement.issues.map(
						( { message } ) => message
					) }
				/>
				<Replaces />
			</section>
		</div>
	);
}

function TargetList( { list, title }: { list: List; title: string } ) {
	const { document, edit } = useEditor();
	const catalog = useCatalog();
	const targets = objectAt( document, 'targets' );
	const all = listAt( targets, list );
	const path = `targets/${ list }`;
	const { id, issues } = useAnchor( path );
	const write = ( next: ( items: JsonObject[ string ][] ) => unknown ) =>
		edit( ( now ) => {
			const present = objectAt( now, 'targets' );
			return {
				...now,
				targets: {
					...present,
					[ list ]: next(
						listAt( present, list )
					) as JsonObject[ string ],
				},
			};
		} );

	return (
		<section
			className="cwchoice-section"
			aria-labelledby={ `${ id }-title` }
		>
			<h3 id={ `${ id }-title` }>{ title }</h3>
			<div id={ id } tabIndex={ -1 }>
				<Errors
					id={ `${ id }-errors` }
					messages={ issues.map( ( { message } ) => message ) }
				/>
			</div>
			<ul className="cwchoice-targets">
				{ objectsAt( targets, list ).map( ( target, index ) => (
					<Target
						key={ JSON.stringify( target ) + index }
						target={ target }
						path={ `${ path }/${ index }` }
						text={ targetText( target, catalog.targetName ) }
						onChange={ ( next ) =>
							write( ( items ) => withItem( items, index, next ) )
						}
					/>
				) ) }
			</ul>
			<AddTarget
				hasAll={ list === 'include' && all.length === 0 }
				onAdd={ ( target ) =>
					write( ( items ) => [ ...items, target ] )
				}
			/>
		</section>
	);
}

function Target( {
	target,
	path,
	text,
	onChange,
}: {
	target: JsonObject;
	path: string;
	text: string;
	onChange: ( next: JsonObject | undefined ) => void;
} ) {
	const { id, issues } = useAnchor( path );
	const [ isOpen, setOpen ] = useState( false );

	return (
		<li id={ id } tabIndex={ -1 }>
			<span className="cwchoice-targets__text">{ text }</span>
			{ ! ( 'all' in target ) && (
				<Button
					variant="tertiary"
					size="small"
					aria-expanded={ isOpen }
					onClick={ () => setOpen( ! isOpen ) }
				>
					{ __( 'Narrow down', 'casoware-custom-choices' ) }
				</Button>
			) }
			<RemoveButton
				name={ text }
				onClick={ () => onChange( undefined ) }
			/>
			{ isOpen && (
				<div className="cwchoice-targets__more">
					<p>
						{ __(
							'And it also has to be:',
							'casoware-custom-choices'
						) }
					</p>
					<AddTarget
						hasAll={ false }
						taken={ Object.keys( target ) }
						onAdd={ ( more ) => onChange( { ...target, ...more } ) }
					/>
				</div>
			) }
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</li>
	);
}

/**
 * Buttons for every kind of target.
 *
 * @param props
 * @param props.hasAll Whether the whole shop is offered.
 * @param props.taken  Kinds that the target already has.
 * @param props.onAdd
 */
function AddTarget( {
	hasAll,
	taken = [],
	onAdd,
}: {
	hasAll: boolean;
	taken?: string[];
	onAdd: ( target: JsonObject ) => void;
} ) {
	const labels = targetLabels();
	const [ picks, setPicks ] = useState< TermKind | null >( null );
	const catalog = useCatalog();
	const isFree = ( kind: string ) => ! taken.includes( kind );
	const search = useCallback(
		( text: string, page: number, signal: AbortSignal ) =>
			catalog.searchTerms( picks ?? 'category', text, page, signal ),
		[ catalog, picks ]
	);

	return (
		<div className="cwchoice-buttons">
			{ isFree( 'productId' ) && (
				<ProductButton
					label={ labels.productId ?? '' }
					allowsParents
					onPick={ ( { productId, variationId } ) =>
						onAdd( {
							productId,
							...( variationId ? { variationId } : {} ),
						} )
					}
				/>
			) }
			{ ( [ 'category', 'tag' ] as const )
				.filter( isFree )
				.map( ( kind ) => (
					<Button
						key={ kind }
						variant="secondary"
						size="compact"
						onClick={ () => setPicks( kind ) }
					>
						{ labels[ kind ] }
					</Button>
				) ) }
			{ isFree( 'productType' ) &&
				Object.entries( productTypeLabels() ).map(
					( [ productType, label ] ) => (
						<Button
							key={ productType }
							variant="secondary"
							size="compact"
							onClick={ () => onAdd( { productType } ) }
						>
							{ label }
						</Button>
					)
				) }
			{ hasAll && (
				<Button
					variant="secondary"
					size="compact"
					onClick={ () => onAdd( { all: true } ) }
				>
					{ labels.all }
				</Button>
			) }
			{ picks && (
				<Picker< Term >
					title={ labels[ picks ] ?? '' }
					label={ __( 'Name', 'casoware-custom-choices' ) }
					search={ search }
					onClose={ () => setPicks( null ) }
				>
					{ ( term ) => (
						<div className="cwchoice-picker__result">
							<button
								type="button"
								onClick={ () => {
									onAdd( { [ picks ]: term.id } );
									setPicks( null );
								} }
							>
								<span className="cwchoice-picker__name">
									{ term.name }
								</span>
								<span className="cwchoice-facts">
									<code>{ term.slug }</code>
								</span>
							</button>
						</div>
					) }
				</Picker>
			) }
		</div>
	);
}

interface Other {
	id: string;
	title: string;
}

const searchDefinitions = async (
	text: string,
	page: number,
	signal: AbortSignal
): Promise< Found< Other > > => {
	const { items, pages } = await listDefinitions(
		{ search: text, page, orderby: 'title', order: 'asc' },
		signal
	);
	return {
		items: items.map( ( { key, title } ) => ( { id: key, title } ) ),
		hasMore: page < pages,
	};
};

function Replaces() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( 'replaces' );
	const [ isOpen, setOpen ] = useState( false );
	const [ title, setTitle ] = useState( '' );
	const key = textAt( document, 'replaces' );
	const write = ( replaces: string | undefined ) =>
		edit( ( now ) => withMembers( now, { replaces } ) );

	useOnChange( key, () => {
		setTitle( '' );

		if ( key ) {
			void readDefinition( key )
				.then( ( definition ) => setTitle( definition.title ) )
				.catch( () => undefined );
		}
	} );

	return (
		<div className="cwchoice-control">
			<div className="cwchoice-control__label">
				{ __( 'Replaces', 'casoware-custom-choices' ) }
				<Tip
					text={ __(
						'Where both reach a product, only this definition applies.',
						'casoware-custom-choices'
					) }
				/>
			</div>
			<div className="cwchoice-image">
				{ key && (
					<>
						<a href={ pageUrl( { definition: key } ) }>
							{ title || key }
						</a>
						<Id value={ key } />
					</>
				) }
				<Button
					id={ id }
					variant="secondary"
					size="compact"
					onClick={ () => setOpen( true ) }
				>
					{ __( 'Choose a definition', 'casoware-custom-choices' ) }
				</Button>
				{ key && (
					<RemoveButton
						name={ title || key }
						onClick={ () => write( undefined ) }
					/>
				) }
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			{ isOpen && (
				<Picker< Other >
					title={ __(
						'Choose a definition',
						'casoware-custom-choices'
					) }
					label={ __( 'Title or ID', 'casoware-custom-choices' ) }
					search={ searchDefinitions }
					onClose={ () => setOpen( false ) }
				>
					{ ( other ) =>
						other.id === document.id ? null : (
							<div className="cwchoice-picker__result">
								<button
									type="button"
									onClick={ () => {
										write( other.id );
										setOpen( false );
									} }
								>
									<span className="cwchoice-picker__name">
										{ other.title || other.id }
									</span>
									<span className="cwchoice-facts">
										<code>{ other.id }</code>
									</span>
								</button>
							</div>
						)
					}
				</Picker>
			) }
		</div>
	);
}
