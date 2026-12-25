import { createRoot } from '@wordpress/element';
import { Library } from './library/library';
import { isTemplate } from './model/templates';
import { NewDefinition, OpenDefinition } from './open';
import { CatalogContext } from './parts/context';
import { keepFocus } from './parts/kept-focus';
import { Catalog } from './session/catalog';
import './style.scss';

function Screen() {
	const query = new URLSearchParams( window.location.search );
	const key = query.get( 'definition' );
	const template = query.get( 'template' );

	if ( key ) {
		return <OpenDefinition definitionKey={ key } />;
	}

	return isTemplate( template ) ? (
		<NewDefinition
			template={ template }
			product={ Number( query.get( 'product' ) ) || 0 }
		/>
	) : (
		<Library />
	);
}

const root = document.getElementById( 'cwchoice-editor' );

if ( root ) {
	keepFocus( root );
	createRoot( root ).render(
		<CatalogContext.Provider value={ new Catalog() }>
			<Screen />
		</CatalogContext.Provider>
	);
}
