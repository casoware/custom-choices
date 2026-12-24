import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { localeName } from '../labels';
import { nodeLabel, optionLabel } from '../model/describe';
import {
	isObject,
	type JsonObject,
	objectAt,
	objectsAt,
	textAt,
	withMembers,
} from '../model/json';
import { withChildren } from '../model/nodes';
import { settings } from '../settings';
import { useAnchor } from '../parts/anchors';
import { useEditor } from '../parts/context';
import { Errors, SelectField } from '../parts/fields';

interface Text {
	key: string;
	of: string;
	text: string;
}

/**
 * Every text that a shopper reads, with its key.
 *
 * @param document
 */
function textsOf( document: JsonObject ): Text[] {
	const nodes = withChildren( objectsAt( document, 'nodes' ) );
	const of = ( part: JsonObject, name: string, key: string, all: string[] ) =>
		all.map( ( property ) => ( {
			key: `${ key }.${ property }`,
			of: name,
			text: textAt( part, property ),
		} ) );

	return [
		...nodes.flatMap( ( node ) => [
			...of( node, nodeLabel( node ), textAt( node, 'id' ), [
				'label',
				'help',
				'placeholder',
			] ),
			...objectsAt( node, 'options' ).flatMap( ( option ) =>
				of(
					option,
					`${ nodeLabel( node ) } › ${ optionLabel( option ) }`,
					`${ textAt( node, 'id' ) }.${ textAt( option, 'id' ) }`,
					[ 'label', 'help' ]
				)
			),
		] ),
		...objectsAt( document, 'rules' ).flatMap( ( rule ) =>
			of(
				rule,
				__( 'Rule', 'casoware-custom-choices' ),
				`rules.${ textAt( rule, 'id' ) }`,
				[ 'reason' ]
			)
		),
	].filter( ( { text } ) => text !== '' );
}

/** The texts of the definition in other languages. */
export function TranslationsPanel() {
	const { document, edit } = useEditor();
	const { id, issues } = useAnchor( 'translations' );
	const translations = objectAt( document, 'translations' );
	const locales = [
		...new Set( [
			...settings.locales.slice( 1 ),
			...Object.keys( translations ),
		] ),
	];
	const [ locale, setLocale ] = useState( locales[ 0 ] ?? '' );
	const texts = objectAt( translations, locale );
	const write = ( key: string, text: string ) =>
		edit( ( now ) => {
			const all = objectAt( now, 'translations' );
			const own = withMembers( objectAt( all, locale ), {
				[ key ]: text || undefined,
			} );
			const next = withMembers( all, {
				[ locale ]: Object.keys( own ).length > 0 ? own : undefined,
			} );
			return withMembers( now, {
				translations: Object.keys( next ).length > 0 ? next : undefined,
			} );
		}, `translations/${ locale }/${ key }` );

	return (
		<div className="cwchoice-panel">
			<div className="cwchoice-panel__head">
				<h2 id={ id } tabIndex={ -1 }>
					{ __( 'Translations', 'casoware-custom-choices' ) }
				</h2>
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
			{ locales.length === 0 ? (
				<p>
					{ __(
						'The shop has one language. Install another one in Settings → General to translate the texts.',
						'casoware-custom-choices'
					) }
				</p>
			) : (
				<>
					<SelectField
						label={ __( 'Language', 'casoware-custom-choices' ) }
						value={ locale }
						options={ Object.fromEntries(
							locales.map( ( one ) => [ one, localeName( one ) ] )
						) }
						onChange={ setLocale }
					/>
					{ isObject( texts ) && (
						<Table
							texts={ textsOf( document ) }
							locale={ locale }
							translated={ texts }
							onChange={ write }
						/>
					) }
				</>
			) }
		</div>
	);
}

const Table = ( {
	texts,
	locale,
	translated,
	onChange,
}: {
	texts: Text[];
	locale: string;
	translated: JsonObject;
	onChange: ( key: string, text: string ) => void;
} ) => (
	<table className="widefat striped cwchoice-table">
		<thead>
			<tr>
				<th scope="col">
					{ __( 'Where', 'casoware-custom-choices' ) }
				</th>
				<th scope="col">{ __( 'Text', 'casoware-custom-choices' ) }</th>
				<th scope="col">
					{ __( 'Translation', 'casoware-custom-choices' ) }
				</th>
			</tr>
		</thead>
		<tbody>
			{ texts.map( ( { key, of, text } ) => (
				<tr key={ key }>
					<td>{ of }</td>
					<td id={ `cwchoice-text-${ key }` }>{ text }</td>
					<td>
						<input
							type="text"
							lang={ locale.replace( '_', '-' ) }
							value={ textAt( translated, key ) }
							aria-labelledby={ `cwchoice-text-${ key }` }
							onChange={ ( { target } ) =>
								onChange( key, target.value )
							}
						/>
					</td>
				</tr>
			) ) }
		</tbody>
	</table>
);
