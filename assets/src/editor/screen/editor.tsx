import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Notice,
	Spinner,
} from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TargetsPanel } from '../document/targets';
import { SettingsPanel } from '../document/settings-panel';
import { TranslationsPanel } from '../document/translations';
import { Glossary } from '../model/describe';
import type { Place } from '../model/issues';
import { placeOf } from '../model/issues';
import {
	type JsonObject,
	objectsAt,
	printJson,
	withMembers,
} from '../model/json';
import { fixedParts } from '../model/nodes';
import { NodePanel } from '../node/node-panel';
import { AnchorContext, Anchors, useAnchors } from '../parts/anchors';
import { useCatalog, type Editor, EditorContext } from '../parts/context';
import { Preview } from '../preview/preview';
import { RulePanel } from '../rule/rule-panel';
import {
	type Change,
	changeStatus,
	cloneDefinition,
	type Definition,
	publishDefinition,
	rollbackDefinition,
} from '../session/api';
import type { EditorSession, Snapshot } from '../session/session';
import { pageUrl } from '../settings';
import { useAnnouncer } from './announcer';
import { Badge } from './badge';
import { ChangeDialog } from './change-dialog';
import { Conflict } from './conflict';
import { copyTitle } from './copy-title';
import { exportFile } from './export-file';
import { Outline } from './outline';
import {
	countText,
	IssueList,
	issuesOfParts,
	present,
	WarningList,
	warningText,
} from './problems';
import { Revisions } from './revisions';

const NOTHING: never[] = [];

/** The key that is held for shortcuts on this system. */
const isApple = /Mac|iP(hone|ad|od)/.test( navigator.platform );

/**
 * Everything to edit one definition.
 *
 * @param props
 * @param props.session
 */
export function EditorScreen( { session }: { session: EditorSession } ) {
	const snapshot = useSyncExternalStore( session.subscribe, session.read );
	const { history, stored, checked } = snapshot;
	const { document, title } = history.present;
	const [ place, setPlace ] = useState< Place >( { kind: 'targets' } );
	const [ announce, announcer ] = useAnnouncer();
	const [ anchors ] = useState( () => new Anchors() );
	const [ showsPreview, setShowsPreview ] = useState( true );
	const [ asked, setAsked ] = useState< {
		change: Change;
		revision?: number;
	} | null >( null );
	const [ showsRevisions, setShowsRevisions ] = useState( false );
	const [ said, setSaid ] = useState( '' );
	const [ failure, setFailure ] = useState( '' );
	const catalog = useCatalog();
	const names = catalog.read();
	const words = useMemo(
		() => new Glossary( document, catalog.productName ),
		// The names of products arrive later.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ document, catalog, names ]
	);
	const issues = useMemo(
		() =>
			checked
				? present( checked.result.issues, checked.document, document )
				: NOTHING,
		[ checked, document ]
	);
	const problems = checked?.result.problems ?? NOTHING;
	const warnings = checked?.result.warnings ?? NOTHING;
	// Beside their source there is no difference between a wrong text and a product that cannot be sold.
	const placed = useMemo(
		() =>
			checked
				? [
						...issues,
						...present(
							issuesOfParts(
								checked.result.problems,
								checked.document
							),
							checked.document,
							document
						),
					]
				: NOTHING,
		[ checked, document, issues ]
	);
	const focus = useRef< string | null >( null );
	const centre = useRef< HTMLDivElement >( null );

	useEffect( () => anchors.show( placed ), [ anchors, placed ] );
	useLeaveWarning( session );
	useShortcuts( session );
	useAddress( stored );

	useEffect( () => {
		if ( focus.current !== null ) {
			const path = focus.current;
			focus.current = null;

			if ( ! anchors.focus( path ) ) {
				centre.current?.querySelector( 'h2' )?.focus();
			}
		}
	} );

	const go = useCallback( ( next: Place ) => setPlace( next ), [] );
	const edit = useCallback< Editor[ 'edit' ] >(
		( change, typing ) =>
			session.edit(
				( content ) => ( {
					...content,
					document: change( content.document ),
				} ),
				typing
			),
		[ session ]
	);
	const lead = ( path: string ) => {
		focus.current = path;
		setPlace( placeOf( path ) );
	};
	const editor: Editor = {
		session,
		document,
		edit,
		place,
		go,
		lead,
		announce,
		catalog,
		words,
	};
	const wrong = ( at: Place ) =>
		placed.filter( ( { path } ) => {
			const own = placeOf( path );
			return (
				own.kind === at.kind &&
				( 'index' in own ? own.index : 0 ) ===
					( 'index' in at ? at.index : 0 )
			);
		} ).length;

	return (
		<EditorContext.Provider value={ editor }>
			<AnchorContext.Provider value={ anchors }>
				<Header
					session={ session }
					snapshot={ snapshot }
					title={ title }
					showsPreview={ showsPreview }
					onPreview={ () => setShowsPreview( ! showsPreview ) }
					onChange={ ( change ) => {
						setSaid( '' );
						setAsked( { change } );
					} }
					onRevisions={ () => setShowsRevisions( true ) }
					onFail={ ( reason ) =>
						setFailure(
							reason instanceof Error ? reason.message : ''
						)
					}
				/>
				{ snapshot.save === 'conflict' && (
					<Conflict
						session={ session }
						onDone={ ( text ) => {
							setPlace( { kind: 'targets' } );
							announce( text );
						} }
					/>
				) }
				{ failure && (
					<Notice
						status="error"
						politeness="assertive"
						onRemove={ () => setFailure( '' ) }
					>
						{ failure }
					</Notice>
				) }
				{ said && (
					<Notice status="success" onRemove={ () => setSaid( '' ) }>
						{ said }
					</Notice>
				) }
				<FixedParts document={ document } />
				{ issues.length + problems.length > 0 && (
					<details className="cwchoice-problems">
						<summary>
							{ countText( issues.length + problems.length ) }
						</summary>
						<IssueList
							issues={ issues }
							problems={ problems }
							document={ document }
							onGo={ lead }
						/>
					</details>
				) }
				{ warnings.length > 0 && (
					<details className="cwchoice-problems is-warning">
						<summary>{ warningText() }</summary>
						<WarningList warnings={ warnings } />
					</details>
				) }
				<div
					className={ `cwchoice-editor${
						showsPreview ? ' has-preview' : ''
					}` }
				>
					<Outline wrong={ wrong } />
					<div className="cwchoice-editor__main" ref={ centre }>
						<Panel place={ place } document={ document } />
					</div>
					{ showsPreview && (
						<Preview definitionKey={ stored?.key ?? '' } />
					) }
				</div>
				{ asked && stored && (
					<ChangeDialog
						definition={ stored }
						change={ asked.change }
						{ ...( asked.revision === undefined
							? {}
							: { revision: asked.revision } ) }
						{ ...( asked.change === 'publish'
							? {
									draft: {
										document,
										text: printJson( document ),
									},
								}
							: {} ) }
						ask={ session.ask }
						onConfirm={ () =>
							session.operate( ( now ) =>
								carryOut( now, asked.change, asked.revision )
							)
						}
						onDone={ ( next ) => {
							const text = doneText( asked.change, next );
							setSaid( text );
							announce( text );

							if ( next.status === 'trashed' ) {
								window.location.assign( pageUrl() );
							}
						} }
						onClose={ () => setAsked( null ) }
						onGo={ lead }
					/>
				) }
				{ showsRevisions && stored && (
					<Revisions
						definition={ stored }
						draft={ document }
						onRollback={ ( revision ) => {
							setShowsRevisions( false );
							setAsked( { change: 'rollback', revision } );
						} }
						onRestore={ ( old, revision ) => {
							edit( ( now ) =>
								withMembers( old, { revision: now.revision } )
							);
							setPlace( { kind: 'targets' } );
							announce(
								sprintf(
									/* translators: %d: number of a revision. */
									__(
										'The draft is now revision %d. Undo brings the other one back.',
										'casoware-custom-choices'
									),
									revision
								)
							);
						} }
						onClose={ () => setShowsRevisions( false ) }
					/>
				) }
				{ announcer }
			</AnchorContext.Provider>
		</EditorContext.Provider>
	);
}

function carryOut( now: Definition, change: Change, revision = 0 ) {
	switch ( change ) {
		case 'publish':
			return publishDefinition(
				now.key,
				now.lockVersion,
				now.publishedRevision
			);
		case 'rollback':
			return rollbackDefinition(
				now.key,
				now.lockVersion,
				now.publishedRevision,
				revision
			);
		case 'pause':
			return changeStatus( now.key, 'paused', now.lockVersion );
		case 'resume':
			return changeStatus( now.key, 'published', now.lockVersion );
		default:
			return changeStatus( now.key, 'trashed', now.lockVersion );
	}
}

function doneText( change: Change, next: Definition ): string {
	switch ( change ) {
		case 'pause':
			return __(
				'Paused. Shoppers do not see these choices any more.',
				'casoware-custom-choices'
			);
		case 'trash':
			return __( 'Moved to the trash.', 'casoware-custom-choices' );
		default:
			return sprintf(
				/* translators: %d: number of a revision. */
				__( 'Revision %d is published.', 'casoware-custom-choices' ),
				next.publishedRevision ?? 1
			);
	}
}

function Panel( { place, document }: { place: Place; document: JsonObject } ) {
	switch ( place.kind ) {
		case 'node': {
			const node = objectsAt( document, 'nodes' )[ place.index ];
			return node ? (
				<NodePanel
					key={ String( node.id ) }
					node={ node }
					index={ place.index }
				/>
			) : (
				<TargetsPanel />
			);
		}
		case 'rule': {
			const rule = objectsAt( document, 'rules' )[ place.index ];
			return rule ? (
				<RulePanel
					key={ String( rule.id ) }
					rule={ rule }
					index={ place.index }
				/>
			) : (
				<TargetsPanel />
			);
		}
		case 'translations':
			return <TranslationsPanel />;
		case 'settings':
			return <SettingsPanel />;
		default:
			return <TargetsPanel />;
	}
}

const FixedParts = ( { document }: { document: JsonObject } ) => {
	const { nodes, parents } = fixedParts( document );

	return nodes.length + parents.length > 0 ? (
		<Notice status="info" isDismissible={ false }>
			{ __(
				'This definition has parts that this screen cannot edit yet. They stay as they are.',
				'casoware-custom-choices'
			) }
		</Notice>
	) : null;
};

function Header( {
	session,
	snapshot,
	title,
	showsPreview,
	onPreview,
	onChange,
	onRevisions,
	onFail,
}: {
	session: EditorSession;
	snapshot: Snapshot;
	title: string;
	showsPreview: boolean;
	onPreview: () => void;
	onChange: ( change: Change ) => void;
	onRevisions: () => void;
	onFail: ( reason: unknown ) => void;
} ) {
	const { stored, history } = snapshot;
	const can = stored?.can;
	const isWrong = useAnchors().hasWrongText;
	const key = isApple ? '⌘' : 'Ctrl+';

	return (
		<header className="cwchoice-header">
			<h1 className="screen-reader-text">
				{ title || __( 'New definition', 'casoware-custom-choices' ) }
			</h1>
			<Button
				href={ pageUrl() }
				icon="arrow-left-alt2"
				size="compact"
				label={ __( 'All definitions', 'casoware-custom-choices' ) }
			/>
			<input
				type="text"
				className="cwchoice-header__title"
				aria-label={ __(
					'Title for staff',
					'casoware-custom-choices'
				) }
				placeholder={ __( 'Title', 'casoware-custom-choices' ) }
				value={ title }
				maxLength={ 200 }
				onChange={ ( { target } ) =>
					session.edit(
						( content ) => ( { ...content, title: target.value } ),
						'title'
					)
				}
			/>
			{ stored && <Badge definition={ stored } /> }
			<SaveState session={ session } snapshot={ snapshot } />
			<div className="cwchoice-header__buttons">
				<Button
					icon="undo"
					size="compact"
					label={ __( 'Undo', 'casoware-custom-choices' ) }
					shortcut={ `${ key }Z` }
					disabled={ history.past.length === 0 }
					accessibleWhenDisabled
					onClick={ session.undo }
				/>
				<Button
					icon="redo"
					size="compact"
					label={ __( 'Redo', 'casoware-custom-choices' ) }
					shortcut={ isApple ? '⇧⌘Z' : 'Ctrl+Shift+Z' }
					disabled={ history.future.length === 0 }
					accessibleWhenDisabled
					onClick={ session.redo }
				/>
				<Button
					variant="tertiary"
					size="compact"
					aria-pressed={ showsPreview }
					onClick={ onPreview }
				>
					{ __( 'Preview', 'casoware-custom-choices' ) }
				</Button>
				<Button
					variant="primary"
					size="compact"
					disabled={ ! can?.publish || isWrong }
					accessibleWhenDisabled
					onClick={ async () => {
						if ( await session.flush() ) {
							onChange( 'publish' );
						}
					} }
				>
					{ __( 'Publish…', 'casoware-custom-choices' ) }
				</Button>
				{ stored && (
					<DropdownMenu
						icon="ellipsis"
						label={ __( 'More', 'casoware-custom-choices' ) }
						toggleProps={ { size: 'compact' } }
						popoverProps={ { className: 'cwchoice-menu' } }
					>
						{ ( { onClose } ) => {
							const item = (
								label: string,
								run: () => void,
								isOff = false
							) => (
								<MenuItem
									disabled={ isOff }
									onClick={ () => {
										onClose();
										run();
									} }
								>
									{ label }
								</MenuItem>
							);

							return (
								<>
									<MenuGroup>
										{ item(
											__(
												'Revisions',
												'casoware-custom-choices'
											),
											onRevisions
										) }
										{ item(
											__(
												'Export',
												'casoware-custom-choices'
											),
											() =>
												exportFile(
													stored.key,
													printJson(
														session.content.document
													)
												)
										) }
										{ item(
											__(
												'Clone',
												'casoware-custom-choices'
											),
											() =>
												void session.ask( () =>
													cloneDefinition(
														stored.key,
														copyTitle( title )
													)
														.then(
															( { key: id } ) =>
																window.location.assign(
																	pageUrl( {
																		definition:
																			id,
																	} )
																)
														)
														.catch( onFail )
												)
										) }
									</MenuGroup>
									<MenuGroup>
										{ can?.pause &&
											item(
												__(
													'Pause…',
													'casoware-custom-choices'
												),
												() => onChange( 'pause' )
											) }
										{ can?.resume &&
											item(
												__(
													'Resume…',
													'casoware-custom-choices'
												),
												() => onChange( 'resume' )
											) }
										{ item(
											__(
												'Move to the trash…',
												'casoware-custom-choices'
											),
											() => onChange( 'trash' ),
											! can?.trash
										) }
									</MenuGroup>
								</>
							);
						} }
					</DropdownMenu>
				) }
			</div>
		</header>
	);
}

function SaveState( {
	session,
	snapshot: { save, error, stored },
}: {
	session: EditorSession;
	snapshot: Snapshot;
} ) {
	const texts: Record< Snapshot[ 'save' ], string > = {
		saved: stored
			? __( 'Saved', 'casoware-custom-choices' )
			: __( 'Not saved yet', 'casoware-custom-choices' ),
		waiting: __( 'Unsaved changes', 'casoware-custom-choices' ),
		saving: __( 'Saving…', 'casoware-custom-choices' ),
		failed: __( 'Could not be saved.', 'casoware-custom-choices' ),
		conflict: __( 'Not saved: conflict', 'casoware-custom-choices' ),
	};

	return (
		<span className={ `cwchoice-save is-${ save }` } role="status">
			{ save === 'saving' && <Spinner /> }
			{ texts[ save ] } { save === 'failed' && error }
			{ save === 'failed' && (
				<Button variant="link" onClick={ () => void session.flush() }>
					{ __( 'Try again', 'casoware-custom-choices' ) }
				</Button>
			) }
		</span>
	);
}

/**
 * The browser asks before a page with unsaved work is left.
 *
 * @param session
 */
function useLeaveWarning( session: EditorSession ): void {
	useEffect( () => {
		const warn = ( event: BeforeUnloadEvent ) => {
			if ( session.isDirty ) {
				event.preventDefault();
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ session ] );
}

function useShortcuts( session: EditorSession ): void {
	useEffect( () => {
		const press = ( event: KeyboardEvent ) => {
			const isInDialog =
				event.target instanceof Element &&
				event.target.closest( '.components-modal__frame' ) !== null;

			if (
				isInDialog ||
				event.altKey ||
				! ( isApple ? event.metaKey : event.ctrlKey )
			) {
				return;
			}

			const key = event.key.toLowerCase();

			if ( key === 'z' ) {
				event.preventDefault();
				( event.shiftKey ? session.redo : session.undo )();
			} else if ( key === 'y' && ! isApple ) {
				event.preventDefault();
				session.redo();
			} else if ( key === 's' ) {
				event.preventDefault();
				void session.flush();
			}
		};
		window.addEventListener( 'keydown', press );
		return () => window.removeEventListener( 'keydown', press );
	}, [ session ] );
}

/**
 * The address names the definition as soon as it is stored, so that a reload shows it.
 *
 * @param stored
 */
function useAddress( stored: Definition | null ): void {
	const key = stored?.key;

	useEffect( () => {
		if ( key ) {
			window.history.replaceState(
				null,
				'',
				pageUrl( { definition: key } )
			);
		}
	}, [ key ] );
}
