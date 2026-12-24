import './style.scss';

import { Configurator } from './configurator';
import { announceReady } from './ready';
import type { Config } from './server';

for ( const root of document.querySelectorAll< HTMLElement >(
	'[data-cwchoice-configurator]'
) ) {
	const form = root.closest( 'form' );

	if ( form ) {
		new Configurator(
			root,
			form,
			JSON.parse( root.dataset.cwchoiceConfig ?? '{}' ) as Config
		);
	}
}

announceReady( document );
