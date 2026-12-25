import { Button, Modal, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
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
import type { Waiting } from '../session/carry-out';
import { ApiError } from '../session/error';
import { insist } from '../session/insist';
import { productUrl } from '../settings';
import { useOnChange } from '../parts/context';
import { numberText } from './dates';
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
	/** Carries the change out. Null when nothing has changed. */
	onConfirm: ( waiting: Waiting ) => Promise< Definition | null >;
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
	onHold: 0,
	withoutParts: 0,
};

/** So many products are listed. The numbers count all of them. */
const MOST_ROWS = 200;

/** Milliseconds between two numbers that a screen reader is told. */
const TOLD_EVERY = 20000;

const checkedText = ( {
	checked,
	total,
}: {
	checked: number;
	total: number;
} ) =>
	sprintf(
		/* translators: 1: number of products, 2: number of all products. */
		_n(
			'%1$s of %2$s product checked',
			'%1$s of %2$s products checked',
			total,
			'casoware-custom-choices'
		),
		numberText( checked ),
		numberText( total )
	);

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
	/** How far the present step is, for the eyes. */
	const [ progress, setProgress ] = useState( '' );
	const [ isRetrying, setRetrying ] = useState( false );
	const [ isStopping, setStopping ] = useState( false );
	const isOpen = useRef( true );
	/** Ends the wait for a change that is being carried out. */
	const stop = useRef< AbortController | null >( null );
	const words = wordsOf( change );
	/** Every product is checked before these, which can take a while. */
	const canStop = change !== 'pause' && change !== 'trash';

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
		const closing = new AbortController();

		/**
		 * One question, in turn with other requests.
		 *
		 * @param task Asks it.
		 */
		const ask = async < T, >( task: () => Promise< T > ): Promise< T > => {
			const answer = await insist( () => props.ask( task ), {
				signal: closing.signal,
				onRetry: () => setRetrying( true ),
			} );
			setRetrying( false );
			return answer;
		};

		const look = async () => {
			setStep( 'checking' );
			setProgress( '' );
			setRetrying( false );
			setError( '' );
			setFound( { issues: [], problems: [] } );
			setWarnings( [] );
			setCounts( NOTHING );
			setRows( [] );

			if ( draft ) {
				const all: Found = { issues: [], problems: [] };
				let cursor: number | null | undefined;

				do {
					const at = cursor;
					const part = await ask( () =>
						validateDefinition(
							definition.key,
							draft.text,
							at ?? undefined
						)
					);
					all.issues.push( ...part.issues );
					all.problems.push( ...part.problems );
					cursor = part.next;

					if ( isOpen.current ) {
						setFound( { ...all } );
						setWarnings( ( now ) => [ ...now, ...part.warnings ] );
						setProgress( checkedText( part ) );
					}
				} while (
					cursor !== null &&
					isOpen.current &&
					all.issues.length === 0 &&
					all.problems.length < MOST_ROWS
				);

				if ( ! isOpen.current ) {
					return;
				}

				if ( all.issues.length + all.problems.length > 0 ) {
					setStep( 'ready' );
					return;
				}
			}

			setStep( 'counting' );
			setProgress( '' );
			let hosts = 0;
			let next: number | null = 0;
			let basis: string | undefined;

			while ( next !== null && isOpen.current ) {
				const cursor: number = next;
				const page: ImpactPage = await ask( () =>
					readImpact( definition.key, change, {
						...( revision === undefined ? {} : { revision } ),
						...( cursor > 0 ? { cursor } : {} ),
						...( basis ? { basis } : {} ),
					} )
				);
				basis = page.basis;
				next = page.next;
				hosts += page.counts.hosts;

				if ( isOpen.current ) {
					setProgress(
						sprintf(
							/* translators: %s: number of products and variations. */
							_n(
								'%s so far',
								'%s so far',
								hosts,
								'casoware-custom-choices'
							),
							numberText( hosts )
						)
					);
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
			closing.abort();
			stop.current?.abort();
		};
	} );

	const problems = found.issues.length + found.problems.length;
	const isRefused = problems > 0 || error !== '';

	const confirm = async () => {
		const waiting = new AbortController();
		stop.current = waiting;
		setStep( 'working' );
		setProgress( '' );
		setRetrying( false );
		setStopping( false );
		setError( '' );

		try {
			const next = await props.onConfirm( {
				signal: waiting.signal,
				onRetry: () => setRetrying( true ),
				onProgress: ( now ) => {
					setRetrying( false );
					setProgress( checkedText( now ) );
					setFound( now );
				},
			} );
			onClose();

			if ( next ) {
				props.onDone( next );
			}
		} catch ( reason ) {
			refuse( reason );
		}
	};

	/** The last request can still carry the change out, so the dialog stays until its answer is there. */
	const cancel = () => {
		if ( step !== 'working' ) {
			onClose();
		} else if ( canStop ) {
			setStopping( true );
			stop.current?.abort();
		}
	};

	const isLocked = step === 'working' && ( ! canStop || isStopping );

	return (
		<Modal
			title={ named( words.title, definition.title || definition.key ) }
			onRequestClose={ cancel }
			size="large"
			className="cwchoice-dialog"
			isDismissible={ ! isLocked }
			shouldCloseOnEsc={ ! isLocked }
			shouldCloseOnClickOutside={ false }
		>
			<div className="cwchoice-dialog__state">
				{ step !== 'ready' && ( step !== 'working' || canStop ) && (
					<Spinner />
				) }
				<div role="status">
					{ step !== 'ready' && (
						<NowAndThen
							key={ step }
							title={ busyText( step, {
								canStop,
								isRetrying,
								isStopping,
							} ) }
							progress={ progress }
						/>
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
				{ step !== 'ready' && progress && (
					<span className="cwchoice-dialog__progress">
						{ progress }
					</span>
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
			{ step === 'ready' && ! isRefused && (
				<SaleNotes counts={ counts } />
			) }
			{ ! isRefused && rows.length > 0 && <Rows rows={ rows } /> }
			<div className="cwchoice-dialog__buttons">
				<Button
					variant="tertiary"
					size="compact"
					disabled={ isLocked }
					accessibleWhenDisabled
					onClick={ cancel }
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

function busyText(
	step: Step,
	{
		canStop,
		isRetrying,
		isStopping,
	}: Record< 'canStop' | 'isRetrying' | 'isStopping', boolean >
): string {
	if ( isStopping ) {
		return __( 'Stopping…', 'casoware-custom-choices' );
	}

	if ( isRetrying ) {
		return __(
			'The server did not answer. Trying again…',
			'casoware-custom-choices'
		);
	}

	switch ( step ) {
		case 'checking':
			return __(
				'Checking the definition and its products…',
				'casoware-custom-choices'
			);
		case 'counting':
			return __(
				'Looking at the products of the shop…',
				'casoware-custom-choices'
			);
		default:
			return canStop
				? __(
						'Checking every product before the shop changes…',
						'casoware-custom-choices'
					)
				: '';
	}
}

/**
 * What a screen reader is told of a step that takes long: its name at once, and how far it is now and then.
 *
 * @param props
 * @param props.title
 * @param props.progress
 */
function NowAndThen( {
	title,
	progress,
}: {
	title: string;
	progress: string;
} ) {
	const [ told, setTold ] = useState( '' );
	const latest = useRef( progress );

	useEffect( () => {
		latest.current = progress;
	}, [ progress ] );

	useEffect( () => {
		const timer = setInterval(
			() => setTold( latest.current ),
			TOLD_EVERY
		);
		return () => clearInterval( timer );
	}, [] );

	return (
		<>
			{ title }
			{ told && <span className="screen-reader-text"> { told }</span> }
		</>
	);
}

/**
 * Products for which nothing changes are only counted.
 *
 * @param row
 * @param row.change
 * @param row.prices
 * @param row.issues
 * @param row.sale
 */
const isWorthARow = ( { change, prices, issues, sale }: ImpactRow ) =>
	change === 'added' ||
	change === 'removed' ||
	prices.length > 0 ||
	issues.length > 0 ||
	sale !== null;

function Counts( { counts }: { counts: ImpactPage[ 'counts' ] } ) {
	const { hosts, added, removed, repriced, blocked, onHold } = counts;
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
				_n(
					'%d gets these choices',
					'%d get these choices',
					added,
					'casoware-custom-choices'
				),
				added
			),
		removed > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				_n(
					'%d loses them',
					'%d lose them',
					removed,
					'casoware-custom-choices'
				),
				removed
			),
		repriced > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				_n(
					'%d with new or changed prices',
					'%d with new or changed prices',
					repriced,
					'casoware-custom-choices'
				),
				repriced
			),
		blocked + onHold > 0 &&
			sprintf(
				/* translators: %d: number of products. */
				_n(
					'%d cannot be bought then',
					'%d cannot be bought then',
					blocked + onHold,
					'casoware-custom-choices'
				),
				blocked + onHold
			),
		added + removed + repriced + blocked + onHold === 0 &&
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

/**
 * What to do about products that would be sold without a part that they need, or are not sold because of it.
 *
 * @param props
 * @param props.counts
 */
function SaleNotes( { counts }: { counts: ImpactPage[ 'counts' ] } ) {
	return (
		<>
			{ counts.withoutParts > 0 && (
				<p className="cwchoice-errors">
					{ __(
						'These choices bring parts that have to be chosen. Products that lose them are sold without the parts from then on, at their own price.',
						'casoware-custom-choices'
					) }
				</p>
			) }
			{ counts.onHold > 0 && (
				<p>
					{ __(
						'These choices bring parts that have to be chosen, so nobody can buy a product without them until this definition is published or resumed. To sell a product without its parts, take it out of the products of this definition and publish that. Publishing checks the whole definition: correct first what it reports, such as a part that is gone.',
						'casoware-custom-choices'
					) }
				</p>
			) }
		</>
	);
}

function Rows( { rows }: { rows: ImpactRow[] } ) {
	const labels = {
		added: __( 'gets these choices', 'casoware-custom-choices' ),
		removed: __( 'loses these choices', 'casoware-custom-choices' ),
		kept: __( 'keeps them', 'casoware-custom-choices' ),
		other: '',
	};
	const sales = {
		on_hold: __( 'cannot be bought then', 'casoware-custom-choices' ),
		without_parts: __(
			'is then sold without its parts',
			'casoware-custom-choices'
		),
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
							{ __(
								'Price of each product by itself',
								'casoware-custom-choices'
							) }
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
								{ row.sale && (
									<p className="cwchoice-errors">
										{ sales[ row.sale ] }
									</p>
								) }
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
