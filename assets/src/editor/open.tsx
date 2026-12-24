import { Button, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { Content } from './model/history';
import { newDocument, type Template } from './model/templates';
import { EditorScreen } from './screen/editor';
import {
	createDefinition,
	type Definition,
	readDefinition,
	readRevision,
	saveDefinition,
	validateDefinition,
} from './session/api';
import { contentOf, EditorSession, readContent } from './session/session';
import { pageUrl } from './settings';

const server = {
	create: createDefinition,
	read: readDefinition,
	save: saveDefinition,
	validate: validateDefinition,
};

const start = (
	stored: Definition | null,
	content: Content,
	isSaved?: boolean
) => new EditorSession( server, stored, content, isSaved );

export function NewDefinition( {
	template,
	product,
}: {
	template: Template;
	product: number;
} ) {
	const [ session ] = useState( () =>
		start( null, { title: '', document: newDocument( template, product ) } )
	);
	return <EditorScreen session={ session } />;
}

/**
 * Loads a definition and opens it. A draft that cannot be read is shown as text, with a way out.
 *
 * @param props
 * @param props.definitionKey
 */
export function OpenDefinition( { definitionKey }: { definitionKey: string } ) {
	const [ session, setSession ] = useState< EditorSession | null >( null );
	const [ stored, setStored ] = useState< Definition | null >( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let isOpen = true;
		readDefinition( definitionKey )
			.then( ( definition ) => {
				if ( ! isOpen ) {
					return;
				}

				const content = contentOf( definition );

				if ( content && definition.status !== 'trashed' ) {
					setSession( start( definition, content ) );
				} else {
					setStored( definition );
				}
			} )
			.catch(
				( reason: unknown ) =>
					isOpen &&
					setError( reason instanceof Error ? reason.message : '' )
			);
		return () => {
			isOpen = false;
		};
	}, [ definitionKey ] );

	useEffect( () => () => session?.close(), [ session ] );

	if ( session ) {
		return <EditorScreen session={ session } />;
	}

	if ( ! stored && ! error ) {
		return <Spinner />;
	}

	const recover = async () => {
		if ( ! stored?.publishedRevision ) {
			return;
		}

		try {
			const { document } = await readRevision(
				stored.key,
				stored.publishedRevision
			);
			const content = readContent( stored.title, document );

			if ( content ) {
				setSession( start( stored, content, false ) );
			} else {
				setError(
					__(
						'The published revision cannot be read either.',
						'casoware-custom-choices'
					)
				);
			}
		} catch ( reason ) {
			setError( reason instanceof Error ? reason.message : '' );
		}
	};

	return (
		<>
			<h1>
				{ stored?.title ||
					__( 'Custom Choices', 'casoware-custom-choices' ) }
			</h1>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ stored?.status === 'trashed' && (
				<p>
					{ __(
						'This definition is in the trash. Restore it in the list to edit it.',
						'casoware-custom-choices'
					) }
				</p>
			) }
			{ stored && stored.status !== 'trashed' && (
				<>
					<p>
						{ __(
							'The draft cannot be read. Its text is below, so that nothing is lost.',
							'casoware-custom-choices'
						) }
					</p>
					<textarea
						className="cwchoice-raw"
						readOnly
						rows={ 12 }
						aria-label={ __(
							'Text of the draft',
							'casoware-custom-choices'
						) }
						value={ stored.document }
					/>
					{ stored.publishedRevision !== null && (
						<p>
							<Button
								variant="primary"
								size="compact"
								onClick={ () => void recover() }
							>
								{ __(
									'Go on with the published revision',
									'casoware-custom-choices'
								) }
							</Button>
						</p>
					) }
				</>
			) }
			<p>
				<a href={ pageUrl() }>
					{ __( 'All definitions', 'casoware-custom-choices' ) }
				</a>
			</p>
		</>
	);
}
