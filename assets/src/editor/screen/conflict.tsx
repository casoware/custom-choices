import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { EditorSession } from '../session/session';
import { copyTitle } from './copy-title';

/**
 * Somebody else has changed the definition. The work on this screen stays until the author decides.
 *
 * @param props
 * @param props.session
 * @param props.onDone  Gets what happened.
 */
export function Conflict( {
	session,
	onDone,
}: {
	session: EditorSession;
	onDone: ( text: string ) => void;
} ) {
	const [ isBusy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const run = async ( task: () => Promise< void >, text: string ) => {
		setBusy( true );
		setError( '' );

		try {
			await task();
			onDone( text );
		} catch ( reason ) {
			setError( reason instanceof Error ? reason.message : '' );
			setBusy( false );
		}
	};

	return (
		<Notice
			className="cwchoice-conflict"
			status="warning"
			isDismissible={ false }
		>
			<div role="alert">
				<p>
					{ __(
						'Somebody changed this definition in the meantime. Your work is still here, but it is not saved.',
						'casoware-custom-choices'
					) }
				</p>
				{ error && <p className="cwchoice-errors">{ error }</p> }
				<div className="cwchoice-buttons">
					<Button
						variant="primary"
						size="compact"
						disabled={ isBusy }
						onClick={ () =>
							void run(
								() =>
									session.saveAsCopy(
										copyTitle( session.content.title )
									),
								__(
									'Your work is saved as a definition of its own.',
									'casoware-custom-choices'
								)
							)
						}
					>
						{ __(
							'Save mine as a copy',
							'casoware-custom-choices'
						) }
					</Button>
					<Button
						variant="secondary"
						size="compact"
						disabled={ isBusy }
						onClick={ () =>
							void run(
								session.loadTheirs,
								__(
									'The other version is loaded.',
									'casoware-custom-choices'
								)
							)
						}
					>
						{ __(
							'Load theirs, drop mine',
							'casoware-custom-choices'
						) }
					</Button>
				</div>
			</div>
		</Notice>
	);
}
