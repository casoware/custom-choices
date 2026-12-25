import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { presetLabels } from '../labels';
import { isObject, textAt, withMembers } from '../model/json';
import { useAnchor } from '../parts/anchors';
import { Id } from '../parts/buttons';
import { useEditor } from '../parts/context';
import { Errors, SelectField } from '../parts/fields';

/** Preset and the saved example. */
export function SettingsPanel() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( '' );

	return (
		<div className="cwchoice-panel">
			<div className="cwchoice-panel__head">
				<h2 id={ id } tabIndex={ -1 }>
					{ __( 'Settings', 'casoware-custom-choices' ) }
				</h2>
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<div className="cwchoice-row">
				<SelectField
					label={ __( 'Preset', 'casoware-custom-choices' ) }
					path="preset"
					value={ textAt( document, 'preset' ) }
					options={ {
						fields: presetLabels().fields ?? '',
						accessories: presetLabels().accessories ?? '',
						// The others are kept, but cannot be chosen yet.
						...Object.fromEntries(
							Object.entries( presetLabels() ).filter(
								( [ key ] ) => key === document.preset
							)
						),
					} }
					onChange={ ( preset ) =>
						edit( ( now ) => ( { ...now, preset } ) )
					}
				/>
			</div>
			<Example />
			<Id value={ textAt( document, 'id' ) } />
		</div>
	);
}

function Example() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( 'example' );
	const hasExample = isObject( document.example );

	return (
		<section className="cwchoice-section">
			<h3 id={ id } tabIndex={ -1 }>
				{ __( 'Example', 'casoware-custom-choices' ) }
			</h3>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			<p>
				{ hasExample
					? __(
							'A selection that can be bought is saved with the definition. The preview starts with it.',
							'casoware-custom-choices'
						)
					: __(
							'None. Save one from the preview when publishing asks for it: it proves that the choices can be bought.',
							'casoware-custom-choices'
						) }
			</p>
			{ hasExample && (
				<Button
					variant="secondary"
					size="compact"
					onClick={ () =>
						edit( ( now ) =>
							withMembers( now, { example: undefined } )
						)
					}
				>
					{ __( 'Remove the example', 'casoware-custom-choices' ) }
				</Button>
			) }
		</section>
	);
}
