import { __, sprintf } from '@wordpress/i18n';

export const copyTitle = ( title: string ) =>
	sprintf(
		/* translators: %s: title of a definition. */
		__( '%s (copy)', 'casoware-custom-choices' ),
		title
	);
