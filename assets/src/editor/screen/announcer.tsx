import { useCallback, useState } from '@wordpress/element';

/** A place that screen readers read out, and what writes to it. */
export function useAnnouncer(): [ ( text: string ) => void, JSX.Element ] {
	const [ said, setSaid ] = useState( { text: '', turn: 0 } );
	const announce = useCallback(
		( text: string ) =>
			setSaid( ( { turn } ) => ( { text, turn: turn + 1 } ) ),
		[]
	);

	return [
		announce,
		<div
			key="announcer"
			className="cwchoice-announcer"
			role="status"
			aria-live="polite"
		>
			{ /* A new element is read again, even with the same text. */ }
			{ said.text && <span key={ said.turn }>{ said.text }</span> }
		</div>,
	];
}
