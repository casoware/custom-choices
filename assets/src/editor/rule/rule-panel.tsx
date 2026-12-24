import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { newId } from '../model/ids';
import {
	isObject,
	type JsonObject,
	listAt,
	objectsAt,
	textAt,
	withItem,
	withMembers,
} from '../model/json';
import { useAnchor } from '../parts/anchors';
import { Id } from '../parts/buttons';
import { useEditor } from '../parts/context';
import { Errors, TextField } from '../parts/fields';
import { ConditionEditor, newCondition } from './condition';
import { EffectEditor, newEffect } from './effect';

export const newRule = ( document: JsonObject ): JsonObject => ( {
	id: newId( 'r' ),
	when: newCondition( document ),
	then: [ newEffect( document ) ],
} );

interface RuleProps {
	rule: JsonObject;
	/** In the document. */
	index: number;
}

/**
 * One rule: when it applies, what it does and what the shopper reads.
 *
 * @param props
 * @param props.rule
 * @param props.index
 */
export function RulePanel( { rule, index }: RuleProps ) {
	const { document, edit, words } = useEditor();
	const path = `rules/${ index }`;
	const { id, issues } = useAnchor( path );
	const write = ( next: JsonObject, typing?: string ) =>
		edit(
			( now ) => ( {
				...now,
				rules: withItem( listAt( now, 'rules' ), index, next ),
			} ),
			typing
		);

	return (
		<div className="cwchoice-panel">
			<div className="cwchoice-panel__head">
				<h2 id={ id } tabIndex={ -1 }>
					{ words.rule( rule ) }
				</h2>
				<DeleteRule index={ index } />
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<section
				className="cwchoice-section"
				aria-label={ __( 'If', 'casoware-custom-choices' ) }
			>
				<h3>{ __( 'If', 'casoware-custom-choices' ) }</h3>
				{ isObject( rule.when ) ? (
					<ConditionEditor
						value={ rule.when }
						path={ `${ path }/when` }
						onChange={ ( when, typing ) =>
							write( { ...rule, when }, typing )
						}
					/>
				) : (
					<Button
						variant="secondary"
						size="compact"
						onClick={ () =>
							write( { ...rule, when: newCondition( document ) } )
						}
					>
						{ __( 'Add a condition', 'casoware-custom-choices' ) }
					</Button>
				) }
			</section>
			<Effects value={ rule } path={ path } onChange={ write } />
			<TextField
				label={ __(
					'Reason that the shopper reads',
					'casoware-custom-choices'
				) }
				tip={ __(
					'Stands beside what the rule disables or requires.',
					'casoware-custom-choices'
				) }
				path={ `${ path }/reason` }
				value={ textAt( rule, 'reason' ) }
				onChange={ ( reason ) =>
					write(
						withMembers( rule, { reason: reason || undefined } ),
						`${ path }/reason`
					)
				}
			/>
			<Id value={ textAt( rule, 'id' ) } />
		</div>
	);
}

function DeleteRule( { index }: { index: number } ) {
	const { document, edit, go, announce } = useEditor();

	return (
		<div className="cwchoice-panel__actions">
			<Button
				variant="tertiary"
				size="small"
				isDestructive
				onClick={ () => {
					const last = objectsAt( document, 'rules' ).length - 2;
					edit( ( now ) => ( {
						...now,
						rules: withItem(
							listAt( now, 'rules' ),
							index,
							undefined
						),
					} ) );
					go(
						last >= 0
							? { kind: 'rule', index: Math.min( index, last ) }
							: { kind: 'targets' }
					);
					announce(
						__(
							'The rule is deleted. Undo brings it back.',
							'casoware-custom-choices'
						)
					);
				} }
			>
				{ __( 'Delete', 'casoware-custom-choices' ) }
			</Button>
		</div>
	);
}

function Effects( {
	value: rule,
	path,
	onChange,
}: {
	value: JsonObject;
	path: string;
	onChange: ( rule: JsonObject, typing?: string ) => void;
} ) {
	const { document } = useEditor();
	const effects = listAt( rule, 'then' );
	const write = ( at: number, next?: JsonObject, typing?: string ) =>
		onChange( { ...rule, then: withItem( effects, at, next ) }, typing );

	return (
		<section
			className="cwchoice-section"
			aria-label={ __( 'Then', 'casoware-custom-choices' ) }
		>
			<h3>{ __( 'Then', 'casoware-custom-choices' ) }</h3>
			{ effects.map(
				( effect, at ) =>
					isObject( effect ) && (
						<EffectEditor
							key={ at }
							value={ effect }
							path={ `${ path }/then/${ at }` }
							onChange={ ( next, typing ) =>
								write( at, next, typing )
							}
							onRemove={
								effects.length > 1
									? () => write( at )
									: undefined
							}
						/>
					)
			) }
			<Button
				variant="secondary"
				size="compact"
				onClick={ () =>
					onChange( {
						...rule,
						then: [ ...effects, newEffect( document ) ],
					} )
				}
			>
				{ __( 'Add an effect', 'casoware-custom-choices' ) }
			</Button>
		</section>
	);
}
