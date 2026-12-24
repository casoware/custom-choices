import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { named } from '../labels';
import { request } from '../session/api';
import { settings } from '../settings';
import { useAnchor } from '../parts/anchors';
import { useOnChange } from '../parts/context';
import { Errors } from '../parts/fields';

interface Media {
	source_url: string;
	media_details?: { sizes?: { thumbnail?: { source_url: string } } };
}

/**
 * A picture of the media library.
 *
 * @param props
 * @param props.label
 * @param props.path
 * @param props.value    ID of the attachment.
 * @param props.onChange
 */
export function ImageField( {
	label,
	path,
	value,
	onChange,
}: {
	label: string;
	path: string;
	value: number | undefined;
	onChange: ( value: number | undefined ) => void;
} ) {
	const { id, issues } = useAnchor( path );
	const [ source, setSource ] = useState( '' );

	useOnChange( value ?? 0, () => {
		setSource( '' );

		if ( value ) {
			void request< Media >(
				`wp/v2/media/${ value }?_fields=source_url,media_details`
			)
				.then( ( media ) =>
					setSource(
						media.media_details?.sizes?.thumbnail?.source_url ??
							media.source_url
					)
				)
				.catch( () => undefined );
		}
	} );

	const open = () => {
		const frame = window.wp?.media?.( {
			title: label,
			multiple: false,
			library: { type: 'image' },
			button: {
				text: __( 'Use this picture', 'casoware-custom-choices' ),
			},
		} );
		frame?.on( 'select', () => {
			const picture = frame.state().get( 'selection' ).first();
			if ( picture ) {
				onChange( picture.toJSON().id );
			}
		} );
		frame?.open();
	};

	return (
		<div className="cwchoice-control">
			<div className="cwchoice-control__label">{ label }</div>
			<div className="cwchoice-image">
				{ source && <img src={ source } alt="" /> }
				{ value !== undefined && ! source && <span>#{ value }</span> }
				<Button
					id={ id }
					variant="secondary"
					size="compact"
					disabled={ ! settings.canUpload }
					accessibleWhenDisabled
					aria-label={ named(
						label,
						value === undefined
							? __( 'Choose', 'casoware-custom-choices' )
							: __( 'Replace', 'casoware-custom-choices' )
					) }
					onClick={ open }
				>
					{ value === undefined
						? __( 'Choose', 'casoware-custom-choices' )
						: __( 'Replace', 'casoware-custom-choices' ) }
				</Button>
				{ value !== undefined && (
					<Button
						variant="tertiary"
						size="compact"
						aria-label={ named(
							__( 'Remove', 'casoware-custom-choices' ),
							label
						) }
						onClick={ () => onChange( undefined ) }
					>
						{ __( 'Remove', 'casoware-custom-choices' ) }
					</Button>
				) }
			</div>
			<Errors
				id={ `${ id }-errors` }
				messages={ issues.map( ( { message } ) => message ) }
			/>
		</div>
	);
}
