import { useId } from '@wordpress/element';
import { useAnchor } from './anchors';
import { Errors } from './fields';

export interface CheckItem< K > {
	key: K;
	text: string;
	isDisabled?: boolean | undefined;
	/** Why it is disabled. */
	reason?: string | undefined;
}

/**
 * Several of some values. They keep the order of the list.
 *
 * @param props
 * @param props.label
 * @param props.hideLabel For a label that the surroundings already say.
 * @param props.path      Of the value in the document, for its issues.
 * @param props.items
 * @param props.chosen
 * @param props.onChange
 */
export function Checks< K extends string | number >( {
	label,
	hideLabel = false,
	path,
	items,
	chosen,
	onChange,
}: {
	label: string;
	hideLabel?: boolean;
	path?: string;
	items: CheckItem< K >[];
	chosen: readonly unknown[];
	onChange: ( chosen: K[] ) => void;
} ) {
	const { id, issues } = useAnchor( path );
	const prefix = useId();

	return (
		<fieldset className="cwchoice-checks" id={ id } tabIndex={ -1 }>
			<legend className={ hideLabel ? 'screen-reader-text' : undefined }>
				{ label }
			</legend>
			{ items.map( ( { key, text, isDisabled, reason } ) => (
				<span key={ key } title={ reason || undefined }>
					<input
						id={ `${ prefix }${ key }` }
						type="checkbox"
						disabled={ isDisabled }
						checked={ chosen.includes( key ) }
						onChange={ ( { target } ) =>
							onChange(
								items
									.map( ( item ) => item.key )
									.filter( ( one ) =>
										one === key
											? target.checked
											: chosen.includes( one )
									)
							)
						}
					/>
					<label htmlFor={ `${ prefix }${ key }` }>{ text }</label>
				</span>
			) ) }
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</fieldset>
	);
}
