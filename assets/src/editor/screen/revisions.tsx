import { Button, Modal, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { named } from '../labels';
import { compareDocuments, type Difference } from '../model/diff';
import type { JsonObject } from '../model/json';
import {
	type Definition,
	listRevisions,
	readRevision,
	type Revision,
} from '../session/api';
import { ApiError } from '../session/error';
import { readContent } from '../session/session';
import { moneyFormat, shippingClassName } from '../settings';
import { useCatalog, useOnChange } from '../parts/context';
import { type Pair, SelectField } from '../parts/fields';
import { dateText } from './dates';

const DRAFT = 'draft';

type Documents = Record< string, JsonObject | null >;

/**
 * Every published revision, what is different between two of them, and the way back.
 *
 * @param props
 * @param props.definition
 * @param props.draft      The document on the screen; null when it cannot be read.
 * @param props.onRollback Asks before a revision is published again.
 * @param props.onRestore  Makes a revision the draft. Not there where nothing can be edited.
 * @param props.onClose
 */
export function Revisions( {
	definition,
	draft,
	onRollback,
	onRestore,
	onClose,
}: {
	definition: Definition;
	draft: JsonObject | null;
	onRollback: ( revision: number ) => void;
	onRestore?: ( document: JsonObject, revision: number ) => void;
	onClose: () => void;
} ) {
	const [ list, setList ] = useState< Revision[] | null >( null );
	const [ error, setError ] = useState( '' );
	const [ documents, setDocuments ] = useState< Documents >( {} );
	const [ left, setLeft ] = useState( '' );
	const [ right, setRight ] = useState( draft ? DRAFT : '' );
	const catalog = useCatalog();

	useOnChange( definition.key, () => {
		listRevisions( definition.key )
			.then( ( { items } ) => {
				setList( items );
				setLeft( String( items[ 0 ]?.revision ?? '' ) );
				setRight(
					( now ) => now || String( items[ 1 ]?.revision ?? '' )
				);
			} )
			.catch( ( reason: unknown ) =>
				setError( reason instanceof ApiError ? reason.message : '' )
			);
	} );

	const wanted = [ left, right ].filter(
		( id ) => id && id !== DRAFT && ! ( id in documents )
	);

	useOnChange( wanted.join(), () => {
		wanted.forEach( ( id ) => {
			readRevision( definition.key, Number( id ) )
				.then( ( { document } ) =>
					setDocuments( ( now ) => ( {
						...now,
						[ id ]: readContent( '', document )?.document ?? null,
					} ) )
				)
				.catch( ( reason: unknown ) =>
					setError( reason instanceof ApiError ? reason.message : '' )
				);
		} );
	} );

	const documentOf = ( id: string ) =>
		id === DRAFT ? draft : documents[ id ];
	// The newest first, like the list.
	const names: Pair[] = [
		...( draft
			? [ [ DRAFT, __( 'Draft', 'casoware-custom-choices' ) ] as const ]
			: [] ),
		...( list ?? [] ).map(
			( one ) => [ String( one.revision ), nameOf( one ) ] as const
		),
	];
	const nameBy = new Map( names );
	const before = documentOf( left );
	const after = documentOf( right );
	const picked = list?.find(
		( { revision } ) => String( revision ) === left
	);

	return (
		<Modal
			title={ named(
				__( 'Revisions', 'casoware-custom-choices' ),
				definition.title || definition.key
			) }
			onRequestClose={ onClose }
			size="large"
			className="cwchoice-dialog"
		>
			{ error && (
				<p className="cwchoice-errors" role="alert">
					{ error }
				</p>
			) }
			{ ! list && ! error && <Spinner /> }
			{ list?.length === 0 && (
				<p>
					{ __(
						'Nothing is published yet.',
						'casoware-custom-choices'
					) }
				</p>
			) }
			{ list && list.length > 0 && (
				<>
					<div className="cwchoice-row">
						<SelectField
							label={ __(
								'Revision',
								'casoware-custom-choices'
							) }
							value={ left }
							options={ names.filter(
								( [ id ] ) => id !== DRAFT
							) }
							onChange={ setLeft }
						/>
						<SelectField
							label={ __(
								'Compared with',
								'casoware-custom-choices'
							) }
							value={ right }
							options={ names.filter(
								( [ id ] ) => id !== left
							) }
							onChange={ setRight }
						/>
					</div>
					{ before && after ? (
						<Differences
							list={ compareDocuments( before, after, {
								format: moneyFormat,
								product: catalog.productName,
								target: catalog.targetName,
								shippingClass: shippingClassName,
							} ) }
							before={ nameBy.get( left ) ?? '' }
							after={ nameBy.get( right ) ?? '' }
						/>
					) : (
						right !== '' &&
						( before === null || after === null ? (
							<p className="cwchoice-errors">
								{ __(
									'One of them cannot be read any more.',
									'casoware-custom-choices'
								) }
							</p>
						) : (
							<Spinner />
						) )
					) }
					<div className="cwchoice-dialog__buttons">
						{ before && onRestore && (
							<Button
								variant="secondary"
								size="compact"
								onClick={ () => {
									onRestore( before, Number( left ) );
									onClose();
								} }
							>
								{ __(
									'Take it over into the draft',
									'casoware-custom-choices'
								) }
							</Button>
						) }
						<Button
							variant="primary"
							size="compact"
							disabled={
								! definition.can.rollback ||
								! picked ||
								picked.isPublished
							}
							accessibleWhenDisabled
							onClick={ () => onRollback( Number( left ) ) }
						>
							{ __(
								'Publish this revision again',
								'casoware-custom-choices'
							) }
						</Button>
					</div>
				</>
			) }
		</Modal>
	);
}

const nameOf = ( { revision, author, createdAt, isPublished }: Revision ) =>
	[
		isPublished
			? sprintf(
					/* translators: %d: number of a revision. */
					__( 'Revision %d (published)', 'casoware-custom-choices' ),
					revision
				)
			: sprintf(
					/* translators: %d: number of a revision. */
					__( 'Revision %d', 'casoware-custom-choices' ),
					revision
				),
		dateText( createdAt ),
		author.name,
	]
		.filter( Boolean )
		.join( ' · ' );

const Differences = ( {
	list,
	before,
	after,
}: {
	list: Difference[];
	before: string;
	after: string;
} ) => {
	const labels = {
		added: __( 'added', 'casoware-custom-choices' ),
		removed: __( 'removed', 'casoware-custom-choices' ),
		changed: __( 'changed', 'casoware-custom-choices' ),
		moved: __( 'moved', 'casoware-custom-choices' ),
	};

	return list.length === 0 ? (
		<p>{ __( 'There is no difference.', 'casoware-custom-choices' ) }</p>
	) : (
		<div
			className="cwchoice-dialog__scroll"

			tabIndex={ 0 }
			role="region"
			aria-label={ __( 'Differences', 'casoware-custom-choices' ) }
		>
			<table className="widefat striped cwchoice-table">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Where', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">
							{ __( 'Change', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">{ before }</th>
						<th scope="col">{ after }</th>
					</tr>
				</thead>
				<tbody>
					{ list.map( ( one, index ) => (
						<tr key={ index }>
							<td>
								{ [ one.where, one.what ]
									.filter( Boolean )
									.join( ': ' ) }
							</td>
							<td>{ labels[ one.kind ] }</td>
							<td>{ one.before }</td>
							<td>{ one.after }</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
};
