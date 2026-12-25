import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { packageLabels, presetLabels, weightLabels } from '../labels';
import {
	isObject,
	type JsonObject,
	numberAt,
	objectAt,
	textAt,
	withMembers,
} from '../model/json';
import { propertyLabels } from '../model/values';
import { useAnchor } from '../parts/anchors';
import { Id } from '../parts/buttons';
import { useEditor } from '../parts/context';
import { Errors, IntegerField, type Pair, SelectField } from '../parts/fields';
import { setters } from '../parts/part';
import { WarningList } from '../screen/problems';
import { settings, shippingClassName } from '../settings';

const SIZES = [ 'lengthMm', 'widthMm', 'heightMm' ] as const;

/** What describes the package of an assembled product, by when it counts. */
const COUNTS: Record< string, ( weight: string ) => boolean > = {
	weight: () => true,
	fixedGrams: ( weight ) => weight === 'fixed',
	tareGrams: ( weight ) => weight === 'tare_plus_parts',
	lengthMm: () => true,
	widthMm: () => true,
	heightMm: () => true,
	shippingClass: () => true,
};

/**
 * Members that have no effect with the mode and the weight of the package.
 *
 * @param pack Of the document.
 */
const idleIn = ( pack: JsonObject ): string[] =>
	Object.keys( pack ).filter(
		( key ) =>
			COUNTS[ key ] &&
			( pack.mode !== 'assembled' ||
				! COUNTS[ key ]( textAt( pack, 'weight' ) ) )
	);

/** Preset, package and the saved example. */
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
			<Shipping />
			<Example />
			<Id value={ textAt( document, 'id' ) } />
		</div>
	);
}

function Shipping() {
	const { document, edit, warnings } = useEditor();
	const pack = objectAt( document, 'package' );
	const mode = textAt( pack, 'mode' ) || 'host';
	const weight = textAt( pack, 'weight' ) || 'host';
	const shippingClass = numberAt( pack, 'shippingClass' );
	const labels = propertyLabels();
	const idle = idleIn( pack );
	const weightless = warnings.filter( ( { code } ) =>
		code.startsWith( 'no_weight' )
	);
	const hasSize = SIZES.some( ( key ) => pack[ key ] !== undefined );

	const write = ( changed: JsonObject, typing?: string ) => {
		const next = withMembers(
			changed,
			Object.fromEntries(
				idleIn( changed ).map( ( key ) => [ key, undefined ] )
			)
		);
		// Like the main product is what happens without a package.
		const isNeeded = Object.entries( next ).some(
			( [ key, value ] ) => key !== 'mode' || value !== 'host'
		);
		edit(
			( now ) =>
				withMembers( now, { package: isNeeded ? next : undefined } ),
			typing
		);
	};

	const { typed, chosen } = setters( {
		value: pack,
		path: 'package',
		onChange: write,
	} );
	const integer = ( key: string, problem?: string ) => (
		<IntegerField
			key={ key }
			label={ labels[ key ] ?? key }
			path={ `package/${ key }` }
			problem={ problem }
			value={ numberAt( pack, key ) }
			onChange={ typed( key ) }
		/>
	);

	const classes: Pair[] = settings.shippingClasses.map( ( { id, name } ) => [
		id,
		name,
	] );

	// One that was deleted.
	if (
		shippingClass !== undefined &&
		! classes.some( ( [ id ] ) => id === shippingClass )
	) {
		classes.push( [ shippingClass, shippingClassName( shippingClass ) ] );
	}

	return (
		<section className="cwchoice-section">
			<h3>{ __( 'Shipping', 'casoware-custom-choices' ) }</h3>
			<div className="cwchoice-row cwchoice-row--top">
				<SelectField
					label={ __( 'Package', 'casoware-custom-choices' ) }
					tip={ __(
						'With loose parts, the main product only stands for them and is not shipped.',
						'casoware-custom-choices'
					) }
					path="package"
					value={ mode }
					options={ packageLabels() }
					onChange={ ( next ) => write( { ...pack, mode: next } ) }
				/>
				{ mode === 'assembled' && (
					<>
						<SelectField
							label={ __( 'Weight', 'casoware-custom-choices' ) }
							path="package/weight"
							value={ weight }
							options={ weightLabels() }
							onChange={ ( next ) =>
								write(
									withMembers( pack, {
										weight:
											next === 'host' ? undefined : next,
										...( next === 'tare_plus_parts' && {
											tareGrams: 0,
										} ),
									} )
								)
							}
						/>
						{ weight === 'fixed' &&
							integer(
								'fixedGrams',
								numberAt( pack, 'fixedGrams' )
									? undefined
									: __(
											'Enter the weight that carriers get, more than 0.',
											'casoware-custom-choices'
										)
							) }
						{ weight === 'tare_plus_parts' &&
							integer( 'tareGrams' ) }
						<SelectField
							label={ __(
								'Shipping class',
								'casoware-custom-choices'
							) }
							path="package/shippingClass"
							value={ String( shippingClass ?? '' ) }
							options={ classes }
							empty={ __(
								'That of the main product',
								'casoware-custom-choices'
							) }
							onChange={ ( next ) =>
								chosen( 'shippingClass' )(
									next === '' ? undefined : Number( next )
								)
							}
						/>
					</>
				) }
			</div>
			{ mode === 'assembled' && (
				<div className="cwchoice-row cwchoice-row--top">
					{ SIZES.map( ( key ) =>
						integer(
							key,
							hasSize && pack[ key ] === undefined
								? __(
										'Enter all three sizes, or none.',
										'casoware-custom-choices'
									)
								: undefined
						)
					) }
				</div>
			) }
			{ weightless.length > 0 && <WarningList warnings={ weightless } /> }
			{ idle.length > 0 && (
				<>
					<p>
						{ sprintf(
							/* translators: %s: labels of settings. */
							__(
								'Has no effect with this package: %s',
								'casoware-custom-choices'
							),
							idle
								.map( ( key ) => labels[ key ] ?? key )
								.join( ', ' )
						) }
					</p>
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => write( pack ) }
					>
						{ __( 'Remove', 'casoware-custom-choices' ) }
					</Button>
				</>
			) }
		</section>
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
