import { Button } from '@wordpress/components';
import type { ReactNode } from 'react';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { nodeLabel, optionLabel } from '../model/describe';
import {
	affectedRules,
	clipOf,
	pasteNodes,
	printClip,
	removeNode,
	removeOption,
} from '../model/edits';
import { type JsonObject, objectsAt, textAt } from '../model/json';
import type { Removed } from '../model/rules';
import { copyText } from '../parts/buttons';
import { ConfirmDialog } from '../parts/confirm';
import { type Editor, useEditor } from '../parts/context';

/**
 * What is said after a node was taken out.
 *
 * @param name Of the node.
 */
const deleted = ( name: string ) =>
	sprintf(
		/* translators: %s: label of a choice. */
		__( '%s is deleted. Undo brings it back.', 'casoware-custom-choices' ),
		name
	);

function RuleList( { title, rules }: { title: string; rules: JsonObject[] } ) {
	const { words } = useEditor();

	return rules.length > 0 ? (
		<>
			<p>{ title }</p>
			<ul className="cwchoice-list">
				{ rules.map( ( rule, index ) => (
					<li key={ index }>{ words.rule( rule ) }</li>
				) ) }
			</ul>
		</>
	) : null;
}

/** Deletes something, after a question when rules go or change with it. */
export function useRemoval(): [
	( name: string, removed: Removed, remove: () => void ) => void,
	ReactNode,
] {
	const { document } = useEditor();
	const [ asked, setAsked ] = useState< {
		name: string;
		removed: Removed;
		remove: () => void;
	} | null >( null );
	const affected = asked ? affectedRules( document, asked.removed ) : null;

	return [
		( name, removed, remove ) => {
			const { deleted: gone, changed } = affectedRules(
				document,
				removed
			);

			if ( gone.length + changed.length > 0 ) {
				setAsked( { name, removed, remove } );
			} else {
				remove();
			}
		},
		asked && affected ? (
			<ConfirmDialog
				key="removal"
				title={ sprintf(
					/* translators: %s: label of a choice or option. */
					__( 'Delete %s?', 'casoware-custom-choices' ),
					asked.name
				) }
				action={ __( 'Delete', 'casoware-custom-choices' ) }
				isDestructive
				onConfirm={ asked.remove }
				onClose={ () => setAsked( null ) }
			>
				<RuleList
					title={ __(
						'These rules are deleted, too:',
						'casoware-custom-choices'
					) }
					rules={ affected.deleted }
				/>
				<RuleList
					title={ __(
						'These rules go on without it:',
						'casoware-custom-choices'
					) }
					rules={ affected.changed }
				/>
			</ConfirmDialog>
		) : null,
	];
}

export function useNodeRemoval(): [ ( index: number ) => void, ReactNode ] {
	const { document, edit, go, announce } = useEditor();
	const [ ask, dialog ] = useRemoval();

	return [
		( index ) => {
			const nodes = objectsAt( document, 'nodes' );
			const node = nodes[ index ] ?? {};
			const name = nodeLabel( node );
			ask( name, { node: textAt( node, 'id' ) }, () => {
				edit( ( now ) => removeNode( now, index ) );
				go(
					nodes.length > 1
						? {
								kind: 'node',
								index: Math.min( index, nodes.length - 2 ),
							}
						: { kind: 'targets' }
				);
				announce( deleted( name ) );
			} );
		},
		dialog,
	];
}

/**
 * @param index Of the node with the options.
 */
export function useOptionRemoval(
	index: number
): [ ( at: number ) => void, ReactNode ] {
	const { document, edit, announce } = useEditor();
	const [ ask, dialog ] = useRemoval();

	return [
		( at ) => {
			const node = objectsAt( document, 'nodes' )[ index ] ?? {};
			const option = objectsAt( node, 'options' )[ at ] ?? {};
			const name = optionLabel( option );
			ask(
				name,
				{ node: textAt( node, 'id' ), option: textAt( option, 'id' ) },
				() => {
					edit( ( now ) => removeOption( now, index, at ) );
					announce( deleted( name ) );
				}
			);
		},
		dialog,
	];
}

/**
 * Put a copy of a node below it.
 *
 * @param editor
 * @param editor.document
 * @param editor.edit
 * @param editor.go
 * @param editor.announce
 * @param index           Of the node.
 */
export function duplicateNode(
	{ document, edit, go, announce }: Editor,
	index: number
): void {
	edit( ( now ) => pasteNodes( now, index + 1, clipOf( now, index ) ) );
	go( { kind: 'node', index: index + 1 } );
	announce(
		sprintf(
			/* translators: %s: label of a choice. */
			__( '%s is duplicated.', 'casoware-custom-choices' ),
			nodeLabel( objectsAt( document, 'nodes' )[ index ] ?? {} )
		)
	);
}

export async function copyNode(
	{ document, announce }: Editor,
	index: number
): Promise< void > {
	const isCopied = await copyText( printClip( clipOf( document, index ) ) );
	announce(
		isCopied
			? __(
					'Copied. Paste it into the list of choices here or in another definition.',
					'casoware-custom-choices'
				)
			: __(
					'The browser did not allow access to the clipboard.',
					'casoware-custom-choices'
				)
	);
}

export function NodeActions( { index }: { index: number } ) {
	const editor = useEditor();
	const [ remove, dialog ] = useNodeRemoval();

	return (
		<div className="cwchoice-panel__actions">
			<Button
				variant="tertiary"
				size="small"
				onClick={ () => duplicateNode( editor, index ) }
			>
				{ __( 'Duplicate', 'casoware-custom-choices' ) }
			</Button>
			<Button
				variant="tertiary"
				size="small"
				onClick={ () => void copyNode( editor, index ) }
			>
				{ __( 'Copy', 'casoware-custom-choices' ) }
			</Button>
			<Button
				variant="tertiary"
				size="small"
				isDestructive
				onClick={ () => remove( index ) }
			>
				{ __( 'Delete', 'casoware-custom-choices' ) }
			</Button>
			{ dialog }
		</div>
	);
}
