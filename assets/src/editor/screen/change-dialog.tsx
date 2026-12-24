import { Button, Modal, Spinner } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { named } from '../labels';
import type { JsonObject } from '../model/json';
import {
	type Change,
	type Definition,
	type DefinitionHead,
	type ImpactPage,
	type ImpactRow,
	type Issue,
	type Problem,
	type Warning,
	readImpact,
	validateDefinition,
} from '../session/api';
import { ApiError } from '../session/error';
import { productUrl } from '../settings';
import { useOnChange } from '../parts/context';
import { countText, IssueList, WarningList, warningText } from './problems';

interface ChangeProps {
	definition: DefinitionHead;
	change: Change;
	/** For a rollback. */
	revision?: number;
	/** Checked first, for a publication. */
	draft?: { document: JsonObject; text: string };
	/** Asks the server in turn with other requests. */
	ask: < T >( task: () => Promise< T > ) => Promise< T >;
	/** Carries the change out. */
	onConfirm: () => Promise< Definition | null >;
	onDone: ( definition: Definition ) => void;
	onClose: () => void;
	/** Opens the place of an issue. */
	onGo?: ( path: string ) => void;
}

interface Found {
	issues: Issue[];
	problems: Problem[];
}

type Step = 'checking' | 'counting' | 'ready' | 'working';

const NOTHING: ImpactPage[ 'counts' ] = {
	hosts: 0,
	added: 0,
	removed: 0,
	kept: 0,
	other: 0,
	repriced: 0,
	blocked: 0,
};

/** So many products are listed. The numbers count all of them. */
const MOST_ROWS = 200;

function wordsOf( change: Change ): { title: string; action: string } {
	switch ( change ) {
		case 'publish':
			return {
				title: __( 'Publish', 'casoware-custom-choices' ),
				action: __( 'Publish', 'casoware-custom-choices' ),
			};
		case 'pause':
			return {
				title: __( 'Pause', 'casoware-custom-choices' ),
				action: __( 'Pause', 'casoware-custom-choices' ),
			};
		case 'resume':
			return {
				title: __( 'Resume', 'casoware-custom-choices' ),
				action: __( 'Resume', 'casoware-custom-choices' ),
			};
		case 'trash':
			return {
				title: __( 'Move to the trash', 'casoware-custom-choices' ),
				action: __( 'Move to the trash', 'casoware-custom-choices' ),
			};
		default:
			return {
				title: __( 'Roll back', 'casoware-custom-choices' ),
				action: __( 'Roll back', 'casoware-custom-choices' ),
			};
	}
}

/**
 * What a change means for the shop, and one question before it happens.
 *
 * @param props
 */
export function ChangeDialog( props: ChangeProps ) {
	const { definition, change, revision, draft, onClose } = props;
	const [ step, setStep ] = useState< Step >( 'checking' );
	const [ found, setFound ] = useState< Found >( {
		issues: [],
		problems: [],
	} );
	const [ warnings, setWarnings ] = useState< Warning[] >( [] );
	const [ counts, setCounts ] = useState( NOTHING );
	const [ rows, setRows ] = useState< ImpactRow[] >( [] );
	const [ error, setError ] = useState( '' );
	const [ round, setRound ] = useState( 0 );
	const isOpen = useRef( true );
	const words = wordsOf( change );

	const refuse = ( reason: unknown ) => {
		if ( ! isOpen.current ) {
			return;
		}

		if ( reason instanceof ApiError && reason.issues.length > 0 ) {
			const { issues, problems } = reason;
			// The refusal names what is wrong with a product in both lists.
			setFound( {
				issues: issues.filter(
					( { error: code, path } ) =>
						! problems.some(
							( one ) => one.error === code && one.path === path
						)
				),
				problems,
			} );
		}

		setError( reason instanceof Error ? reason.message : '' );
		setStep( 'ready' );
	};

	useOnChange( round, () => {
		isOpen.current = true;

		const look = async () => {
			setStep( 'checking' );
			setError( '' );
			setFound( { issues: [], problems: [] } );
			setWarnings( [] );
			setCounts( NOTHING );
			setRows( [] );

			if ( draft ) {
				const all: Found = { issues: [], problems: [] };
				const known: Warning[] = [];
				let cursor: number | null | undefined;

				do {
					const at = cursor;
					const part = await props.ask( () =>
						validateDefinition(
							definition.key,
							draft.text,
							at ?? undefined
						)
					);
					all.issues.push( ...part.issues );
					all.problems.push( ...part.problems );
					known.push( ...part.warnings );
					cursor = part.next;
				} while (
					cursor !== null &&
					isOpen.current &&
					all.issues.length === 0 &&
					all.problems.length < MOST_ROWS
				);

				if ( ! isOpen.current ) {
					return;
				}

				setFound( all );
				setWarnings( known );

				if ( all.issues.length + all.problems.length > 0 ) {
					setStep( 'ready' );
					return;
				}
			}

			setStep( 'counting' );
			let next: number | null = 0;
			let basis: string | undefined;

			while ( next !== null && isOpen.current ) {
				const cursor: number = next;
				const page: ImpactPage = await props.ask( () =>
					readImpact( definition.key, change, {
						...( revision === undefined ? {} : { revision } ),
						...( cursor > 0 ? { cursor } : {} ),
						...( basis ? { basis } : {} ),
					} )
				);
				basis = page.basis;
				next = page.next;

				if ( isOpen.current ) {
					setCounts(
						( now ) =>
							Object.fromEntries(
								Object.entries( now ).map(
									( [ name, count ] ) => [
										name,
										count +
											page.counts[
												name as keyof typeof now
											],
									]
								)
							) as typeof now
					);
					setRows( ( now ) =>
						[ ...now, ...page.rows.filter( isWorthARow ) ].slice(
							0,
							MOST_ROWS
						)
					);
				}
			}

			if ( isOpen.current ) {
				setStep( 'ready' );
			}
		};

		look().catch( refuse );
		return () => {
			isOpen.current = false;
		};
	} );

	const problems = found.issues.length + found.problems.length;
	const isRefused = problems > 0 || error !== '';

	const confirm = async () => {
		setStep( 'working' );
		setError( '' );

		try {
			const next = await props.onConfirm();
			onClose();

			if ( next ) {
				props.onDone( next );
			}
		} catch ( reason ) {
			refuse( reason );
		}
	};

	return (
		<Modal
			title={ named( words.title, definition.title || definition.key ) }
			onRequestClose={ onClose }
			size="large"
			className="cwchoice-dialog"
			isDismissible={ step !== 'working' }
			shouldCloseOnEsc={ step !== 'working' }
			shouldCloseOnClickOutside={ false }
		>
			<div role="status" className="cwchoice-dialog__state">
				{ step === 'checking' && (
					<>
						<Spinner />
						{ __(
							'Checking the definition and its products…',
							'casoware-custom-choices'
						) }
					</>
				) }
				{ step === 'counting' && (
					<>
						<Spinner />
						{ sprintf(
							/* translators: %d: number of products. */
							__(
								'Looking at the products of the shop: %d so far…',
								'casoware-custom-choices'
							),
							counts.hosts
						) }
					</>
				) }
				{ step === 'ready' && problems > 0 && (
					<strong className="cwchoice-errors">
						{ countText( problems ) }
					</strong>
				) }
				{ step === 'ready' && ! isRefused && (
					<Counts counts={ counts } />
				) }
			</div>
			{ error && problems === 0 && (
				<p className="cwchoice-errors" role="alert">
					{ error }
				</p>
			) }
			{ problems > 0 && (
				<IssueList
					issues={ found.issues }
					problems={ found.problems }
					document={ draft?.document ?? {} }
					onGo={ ( path ) => {
						onClose();
						props.onGo?.( path );
					} }
				/>
			) }
			{ step === 'ready' && ! isRefused && warnings.length > 0 && (
				<>
					<strong>{ warningText() }</strong>
					<WarningList warnings={ warnings } />
				</>
			) }
			{ ! isRefused && rows.length > 0 && <Rows rows={ rows } /> }
			<div className="cwchoice-dialog__buttons">
				<Button
					variant="tertiary"
					size="compact"
					disabled={ step === 'working' }
					onClick={ onClose }
				>
					{ __( 'Cancel', 'casoware-custom-choices' ) }
				</Button>
				{ isRefused && step === 'ready' && (
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => setRound( round + 1 ) }
					>
						{ __( 'Check again', 'casoware-custom-choices' ) }
					</Button>
				) }
				<Button
					variant="primary"
					size="compact"
					isDestructive={ change === 'trash' }
					isBusy={ step === 'working' }
					disabled={ step !== 'ready' || isRefused }
					accessibleWhenDisabled
					onClick={ () => void confirm() }
				>
					{ words.action }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Products for which nothing changes are only counted.
 *
 * @param row
 * @param row.change
 * @param row.prices
 * @param row.issues
 */
const isWorthARow = ( { change, prices, issues }: ImpactRow ) =>
	change === 'added' ||
	change === 'removed' ||
	prices.length > 0 ||
	issues.length > 0;

function Counts( { counts }: { counts: ImpactPage[ 'counts' ] } ) {
	const { hosts, added, removed, repriced, blocked } = counts;
	const facts = [
		sprintf(
			/* translators: %d: number of products and variations with a price of their own. */
			_n(
				'%d product or variation concerned',
				'%d products and variations concerned',
				hosts,
				'casoware-custom-choices'
			),
			hosts
		),
		added > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				__( '%d get these choices', 'casoware-custom-choices' ),
				added
			),
		removed > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				__( '%d lose them', 'casoware-custom-choices' ),
				removed
			),
		repriced > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				__(
					'%d with new or changed prices',
					'casoware-custom-choices'
				),
				repriced
			),
		blocked > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				__( '%d cannot be bought then', 'casoware-custom-choices' ),
				blocked
			),
		added + removed + repriced + blocked === 0 &&
			__( 'prices stay the same', 'casoware-custom-choices' ),
	].filter( Boolean );

	return (
		<ul className="cwchoice-counts">
			{ facts.map( ( fact, index ) => (
				<li key={ index }>{ fact }</li>
			) ) }
		</ul>
	);
}

function Rows( { rows }: { rows: ImpactRow[] } ) {
	const labels = {
		added: __( 'gets these choices', 'casoware-custom-choices' ),
		removed: __( 'loses these choices', 'casoware-custom-choices' ),
		kept: __( 'keeps them', 'casoware-custom-choices' ),
		other: '',
	};

	return (
		<div
			className="cwchoice-dialog__scroll"
			tabIndex={ 0 }
			role="region"
			aria-label={ __( 'Products', 'casoware-custom-choices' ) }
		>
			<table className="widefat striped cwchoice-table">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Product', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">
							{ __( 'Change', 'casoware-custom-choices' ) }
						</th>
						<th scope="col">
							{ __( 'Prices', 'casoware-custom-choices' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ `${ row.productId }/${ row.variationId }` }>
							<td>
								<a
									href={ productUrl( row.productId ) }
									target="_blank"
									rel="noreferrer"
								>
									{ row.name || `#${ row.productId }` }
									<span className="screen-reader-text">
										{ __(
											'(opens in a new tab)',
											'casoware-custom-choices'
										) }
									</span>
								</a>
							</td>
							<td>
								{ labels[ row.change ] }
								{ row.issues.map( ( issue, index ) => (
									<p
										key={ index }
										className="cwchoice-errors"
									>
										{ issue.message }
									</p>
								) ) }
							</td>
							<td>
								{ row.prices.map( ( price ) => (
									<div key={ price.path + price.change }>
										{ named(
											price.name,
											[
												price.beforeText,
												price.afterText,
											]
												.filter( Boolean )
												.join( ' → ' )
										) }
										{ price.change === 'removed' && (
											<em>
												{ __(
													'removed',
													'casoware-custom-choices'
												) }
											</em>
										) }
									</div>
								) ) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}
