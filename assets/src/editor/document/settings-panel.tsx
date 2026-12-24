import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { packageLabels, presetLabels, weightLabels } from '../labels';
import {
	isObject,
	numberAt,
	objectAt,
	textAt,
	withMembers,
} from '../model/json';
import { useAnchor } from '../parts/anchors';
import { Id } from '../parts/buttons';
import { useEditor } from '../parts/context';
import { Errors, IntegerField, SelectField } from '../parts/fields';

/** Preset, package and the saved example. */
export function SettingsPanel() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( '' );
	const pack = objectAt( document, 'package' );
	const weight = textAt( pack, 'weight' );
	const writePackage = ( next: typeof pack, typing?: string ) =>
		edit(
			( now ) =>
				withMembers( now, {
					package:
						Object.keys( next ).length === 0 ||
						( next.mode === 'host' &&
							Object.keys( next ).length === 1 )
							? undefined
							: next,
				} ),
			typing
		);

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
			<section className="cwchoice-section">
				<h3>{ __( 'Shipping', 'casoware-custom-choices' ) }</h3>
				<div className="cwchoice-row">
					<SelectField
						label={ __( 'Package', 'casoware-custom-choices' ) }
						path="package"
						value={ textAt( pack, 'mode' ) || 'host' }
						options={ packageLabels() }
						onChange={ ( mode ) =>
							writePackage( { ...pack, mode } )
						}
					/>
					<SelectField
						label={ __( 'Weight', 'casoware-custom-choices' ) }
						path="package/weight"
						value={ weight || 'host' }
						options={ weightLabels() }
						onChange={ ( next ) =>
							writePackage(
								withMembers(
									{ mode: 'host', ...pack },
									{
										weight:
											next === 'host' ? undefined : next,
										fixedGrams:
											next === 'fixed'
												? ( pack.fixedGrams ?? 0 )
												: undefined,
										tareGrams:
											next === 'tare_plus_parts'
												? ( pack.tareGrams ?? 0 )
												: undefined,
									}
								)
							)
						}
					/>
					{ weight === 'fixed' && (
						<IntegerField
							label={ __(
								'Weight in grams',
								'casoware-custom-choices'
							) }
							path="package/fixedGrams"
							value={ numberAt( pack, 'fixedGrams' ) }
							onChange={ ( fixedGrams ) =>
								writePackage(
									withMembers( pack, { fixedGrams } ),
									'package/fixedGrams'
								)
							}
						/>
					) }
					{ weight === 'tare_plus_parts' && (
						<IntegerField
							label={ __(
								'Packaging in grams',
								'casoware-custom-choices'
							) }
							path="package/tareGrams"
							value={ numberAt( pack, 'tareGrams' ) }
							onChange={ ( tareGrams ) =>
								writePackage(
									withMembers( pack, { tareGrams } ),
									'package/tareGrams'
								)
							}
						/>
					) }
				</div>
			</section>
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
