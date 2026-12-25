import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
} from '@wordpress/components';
import type { KeyboardEvent, ReactNode } from 'react';
import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { typeLabels } from '../labels';
import { nodeLabel } from '../model/describe';
import { pasteNodes, readClip } from '../model/edits';
import type { Place } from '../model/issues';
import {
	insertItem,
	type JsonObject,
	listAt,
	moveItem,
	objectsAt,
	textAt,
} from '../model/json';
import {
	addedNode,
	DISPLAY_TYPES,
	isHidden,
	MULTIPLE_TYPES,
	type NodeType,
	NUMBER_TYPES,
	PRODUCT_KINDS,
	SINGLE_TYPES,
	TEXT_TYPES,
	typeOf,
} from '../model/nodes';
import { copyNode, duplicateNode, useNodeRemoval } from '../node/actions';
import { useEditor } from '../parts/context';
import { newRule } from '../rule/rule-panel';

const pathOf = ( place: Place ) =>
	'index' in place ? `${ place.kind }s/${ place.index }` : place.kind;

const isSame = ( one: Place, other: Place ) =>
	one.kind === other.kind &&
	( 'index' in one ? one.index : 0 ) ===
		( 'index' in other ? other.index : 0 );

/**
 * The parts of the definition. One of them is open beside the list.
 *
 * @param props
 * @param props.wrong How many issues a place has.
 */
export function Outline( { wrong }: { wrong: ( place: Place ) => number } ) {
	const editor = useEditor();
	const { document, edit, lead, announce, words } = editor;
	const nodes = objectsAt( document, 'nodes' );
	const rules = objectsAt( document, 'rules' );
	const [ remove, dialog ] = useNodeRemoval();
	const labels = typeLabels();
	usePaste();

	return (
		<nav
			className="cwchoice-outline"
			aria-label={ __(
				'Parts of the definition',
				'casoware-custom-choices'
			) }
		>
			<ul>
				<Item
					place={ { kind: 'targets' } }
					wrong={ wrong }
					name={ __( 'Where it applies', 'casoware-custom-choices' ) }
				/>
			</ul>
			<Head
				title={ __( 'Choices', 'casoware-custom-choices' ) }
				action={ <AddNode /> }
			/>
			<ol>
				{ nodes.map( ( node, index ) => {
					const type = typeOf( node );
					return (
						<Item
							key={ textAt( node, 'id' ) || index }
							place={ { kind: 'node', index } }
							wrong={ wrong }
							name={ nodeLabel( node ) }
							detail={
								type ? labels[ type ] : textAt( node, 'kind' )
							}
							isHidden={ isHidden( node ) }
							list="nodes"
							count={ nodes.length }
							onKey={ ( event ) => {
								if ( event.key === 'Delete' ) {
									event.preventDefault();
									remove( index );
								} else if (
									event.key.toLowerCase() === 'd' &&
									( event.ctrlKey || event.metaKey )
								) {
									event.preventDefault();
									duplicateNode( editor, index );
								}
							} }
							onCopy={ () => void copyNode( editor, index ) }
						/>
					);
				} ) }
			</ol>
			<Head
				title={ __( 'Rules', 'casoware-custom-choices' ) }
				action={
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => {
							edit( ( now ) => ( {
								...now,
								rules: [
									...listAt( now, 'rules' ),
									newRule( now ),
								],
							} ) );
							lead( `rules/${ rules.length }` );
							announce(
								__(
									'A rule is added.',
									'casoware-custom-choices'
								)
							);
						} }
					>
						{ __( 'Add a rule', 'casoware-custom-choices' ) }
					</Button>
				}
			/>
			<ol>
				{ rules.map( ( rule, index ) => (
					<Item
						key={ textAt( rule, 'id' ) || index }
						place={ { kind: 'rule', index } }
						wrong={ wrong }
						name={ words.rule( rule ) }
						list="rules"
						count={ rules.length }
					/>
				) ) }
			</ol>
			<ul className="cwchoice-outline__more">
				<Item
					place={ { kind: 'translations' } }
					wrong={ wrong }
					name={ __( 'Translations', 'casoware-custom-choices' ) }
				/>
				<Item
					place={ { kind: 'settings' } }
					wrong={ wrong }
					name={ __( 'Settings', 'casoware-custom-choices' ) }
				/>
			</ul>
			{ dialog }
		</nav>
	);
}

const Head = ( { title, action }: { title: string; action: ReactNode } ) => (
	<div className="cwchoice-outline__head">
		<h2>{ title }</h2>
		{ action }
	</div>
);

interface ItemProps {
	place: Place;
	name: string;
	detail?: string;
	isHidden?: boolean;
	wrong: ( place: Place ) => number;
	/** For an item that can be moved. */
	list?: 'nodes' | 'rules';
	count?: number;
	onKey?: ( event: KeyboardEvent ) => void;
	onCopy?: () => void;
}

function Item( {
	place,
	name,
	detail,
	isHidden: hides = false,
	wrong,
	list,
	count = 0,
	onKey,
	onCopy,
}: ItemProps ) {
	const editor = useEditor();
	const isOpen = isSame( place, editor.place );
	const issues = wrong( place );
	const button = useRef< HTMLButtonElement >( null );
	const hasMoved = useRef( false );
	const index = 'index' in place ? place.index : 0;

	useEffect( () => {
		if ( hasMoved.current ) {
			hasMoved.current = false;
			button.current?.focus();
		}
	}, [ index ] );

	const move = ( to: number ) => {
		if ( ! list || to < 0 || to >= count ) {
			return;
		}

		hasMoved.current = true;
		editor.edit( ( now ) => ( {
			...now,
			[ list ]: [ ...moveItem( listAt( now, list ), index, to ) ],
		} ) );
		editor.go( follow( editor.place, list, index, to ) );
		editor.announce(
			sprintf(
				/* translators: 1: label, 2: position, 3: number of items. */
				__( '%1$s is now %2$d of %3$d.', 'casoware-custom-choices' ),
				name,
				to + 1,
				count
			)
		);
	};

	return (
		<li className={ isOpen ? 'is-open' : undefined }>
			<button
				ref={ button }
				type="button"
				className="cwchoice-outline__item"
				aria-current={ isOpen ? 'true' : undefined }
				aria-keyshortcuts={
					list ? 'Alt+ArrowUp Alt+ArrowDown' : undefined
				}
				onClick={ () =>
					// The second press goes on to the settings.
					isOpen ? editor.lead( pathOf( place ) ) : editor.go( place )
				}
				onKeyDown={ ( event ) => {
					if ( event.altKey && event.key === 'ArrowUp' ) {
						event.preventDefault();
						move( index - 1 );
					} else if ( event.altKey && event.key === 'ArrowDown' ) {
						event.preventDefault();
						move( index + 1 );
					} else {
						onKey?.( event );
					}
				} }
				onCopy={
					onCopy &&
					( ( event ) => {
						// Selected text on the page is meant otherwise.
						const { defaultView } =
							event.currentTarget.ownerDocument;

						if (
							defaultView?.getSelection()?.isCollapsed ??
							true
						) {
							event.preventDefault();
							onCopy();
						}
					} )
				}
			>
				<span className="cwchoice-outline__name">{ name }</span>
				{ detail && (
					<span className="cwchoice-outline__detail">
						{ hides
							? [
									detail,
									__( 'hidden', 'casoware-custom-choices' ),
								].join( ' · ' )
							: detail }
					</span>
				) }
				{ issues > 0 && (
					<span className="cwchoice-count">
						<span aria-hidden="true">{ issues }</span>
						<span className="screen-reader-text">
							{ sprintf(
								/* translators: %d: number of problems. */
								_n(
									'%d problem',
									'%d problems',
									issues,
									'casoware-custom-choices'
								),
								issues
							) }
						</span>
					</span>
				) }
			</button>
			{ list && isOpen && count > 1 && (
				<span className="cwchoice-move">
					{ (
						[
							[
								'arrow-up-alt2',
								index - 1,
								__( 'Move up', 'casoware-custom-choices' ),
							],
							[
								'arrow-down-alt2',
								index + 1,
								__( 'Move down', 'casoware-custom-choices' ),
							],
						] as const
					 ).map( ( [ icon, to, label ] ) => (
						<Button
							key={ icon }
							icon={ icon }
							size="small"
							label={ label }
							disabled={ to < 0 || to >= count }
							accessibleWhenDisabled
							onClick={ () => {
								move( to );
								// The focus stays on this button to move on.
								hasMoved.current = false;
							} }
						/>
					) ) }
				</span>
			) }
		</li>
	);
}

/**
 * The open place after an item was moved.
 *
 * @param place Open now.
 * @param list  In which something moved.
 * @param from
 * @param to
 */
function follow(
	place: Place,
	list: 'nodes' | 'rules',
	from: number,
	to: number
): Place {
	const kind = list === 'nodes' ? 'node' : 'rule';

	if ( place.kind !== kind ) {
		return place;
	}

	const { index } = place;

	if ( index === from ) {
		return { kind, index: to };
	}

	if ( index > from && index <= to ) {
		return { kind, index: index - 1 };
	}

	return index < from && index >= to ? { kind, index: index + 1 } : place;
}

/** Where a new node goes: below the open one, or at the end. */
function useNextIndex(): number {
	const { document, place } = useEditor();
	return place.kind === 'node'
		? place.index + 1
		: listAt( document, 'nodes' ).length;
}

function AddNode() {
	const { document, edit, go, announce } = useEditor();
	const index = useNextIndex();
	const labels = typeLabels();
	const add = ( node: JsonObject, name: string ) => {
		edit( ( now ) => ( {
			...now,
			nodes: insertItem( listAt( now, 'nodes' ), index, node ),
		} ) );
		go( { kind: 'node', index } );
		announce(
			sprintf(
				/* translators: %s: type of a choice. */
				__( '%s is added.', 'casoware-custom-choices' ),
				name
			)
		);
	};
	const groups: [ string, readonly NodeType[] ][] = [
		[ __( 'Choose', 'casoware-custom-choices' ), SINGLE_TYPES ],
		[ __( 'Choose several', 'casoware-custom-choices' ), MULTIPLE_TYPES ],
		[
			__( 'Products', 'casoware-custom-choices' ),
			[ ...PRODUCT_KINDS, 'toggle' ],
		],
		[
			__( 'Enter', 'casoware-custom-choices' ),
			[ ...TEXT_TYPES, ...NUMBER_TYPES ],
		],
		[ __( 'Show', 'casoware-custom-choices' ), DISPLAY_TYPES ],
	];

	return (
		<DropdownMenu
			icon={ null }
			text={ __( 'Add', 'casoware-custom-choices' ) }
			label={ __( 'Add a choice', 'casoware-custom-choices' ) }
			toggleProps={ {
				variant: 'secondary',
				size: 'compact',
				showTooltip: false,
			} }
			popoverProps={ { className: 'cwchoice-menu' } }
		>
			{ ( { onClose } ) =>
				groups.map( ( [ title, types ] ) => (
					<MenuGroup key={ title } label={ title }>
						{ types.map( ( type ) => (
							<MenuItem
								key={ type }
								onClick={ () => {
									onClose();
									add(
										addedNode( type, document ),
										labels[ type ]
									);
								} }
							>
								{ labels[ type ] }
							</MenuItem>
						) ) }
					</MenuGroup>
				) )
			}
		</DropdownMenu>
	);
}

const isTyping = ( target: EventTarget | null ) =>
	target instanceof HTMLElement &&
	target.closest( 'input, textarea, select, [contenteditable]' ) !== null;

/** Paste copied choices with the keys of the browser, which works without a permission. */
function usePaste(): void {
	const editor = useEditor();
	const index = useNextIndex();
	const latest = useRef( { editor, index } );
	latest.current = { editor, index };

	useEffect( () => {
		const paste = ( event: ClipboardEvent ) => {
			const { edit, go, announce } = latest.current.editor;
			const clip = isTyping( event.target )
				? null
				: readClip(
						event.clipboardData?.getData( 'text/plain' ) ?? ''
					);

			if ( ! clip ) {
				return;
			}

			event.preventDefault();
			const at = latest.current.index;
			edit( ( now ) => pasteNodes( now, at, clip ) );
			go( { kind: 'node', index: at } );
			announce(
				sprintf(
					/* translators: %d: number of choices. */
					_n(
						'%d choice is pasted.',
						'%d choices are pasted.',
						clip.nodes.length,
						'casoware-custom-choices'
					),
					clip.nodes.length
				)
			);
		};
		window.document.addEventListener( 'paste', paste );
		return () => window.document.removeEventListener( 'paste', paste );
	}, [] );
}
