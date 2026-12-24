import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { named } from '../labels';

/**
 * Write to the clipboard, also on pages without HTTPS.
 *
 * @param text To copy.
 */
export async function copyText( text: string ): Promise< boolean > {
	if ( window.isSecureContext ) {
		try {
			await navigator.clipboard.writeText( text );
			return true;
		} catch {
			// The older way may still work.
		}
	}

	return new Promise( ( done ) => {
		const write = ( event: ClipboardEvent ) => {
			event.clipboardData?.setData( 'text/plain', text );
			event.preventDefault();
			event.stopImmediatePropagation();
		};
		document.addEventListener( 'copy', write, {
			capture: true,
			once: true,
		} );
		done( document.execCommand( 'copy' ) );
		document.removeEventListener( 'copy', write, { capture: true } );
	} );
}

export function Id( { value }: { value: string } ) {
	const [ isCopied, setCopied ] = useState( false );

	useEffect( () => {
		const timer = setTimeout( () => setCopied( false ), 2000 );
		return () => clearTimeout( timer );
	}, [ isCopied ] );

	return (
		<span className="cwchoice-id">
			<code>{ value }</code>
			<Button
				icon={ isCopied ? 'yes' : 'admin-page' }
				size="small"
				label={
					isCopied
						? __( 'Copied', 'casoware-custom-choices' )
						: __( 'Copy the ID', 'casoware-custom-choices' )
				}
				onClick={ async () => setCopied( await copyText( value ) ) }
			/>
		</span>
	);
}

/**
 * Buttons that move an item in a list and keep the focus while they do.
 *
 * @param props
 * @param props.name   Of the item.
 * @param props.index  Where it is.
 * @param props.count  Of all items.
 * @param props.onMove Gets the new position.
 */
export function MoveButtons( {
	name,
	index,
	count,
	onMove,
}: {
	name: string;
	index: number;
	count: number;
	onMove: ( to: number ) => void;
} ) {
	const place = useRef< HTMLSpanElement >( null );
	const moved = useRef< 'up' | 'down' | null >( null );

	useEffect( () => {
		// The browser drops the focus when the item changes its place, and when the button is disabled at the end.
		if ( moved.current ) {
			const buttons = place.current?.querySelectorAll( 'button' );
			const button = buttons?.[ moved.current === 'up' ? 0 : 1 ];
			moved.current = null;
			button?.focus();
		}
	}, [ index ] );

	const button = ( way: 'up' | 'down', label: string ) => {
		const to = way === 'up' ? index - 1 : index + 1;

		return (
			<Button
				icon={ way === 'up' ? 'arrow-up-alt2' : 'arrow-down-alt2' }
				size="small"
				label={ named( label, name ) }
				tooltipPosition="top"
				disabled={ to < 0 || to >= count }
				accessibleWhenDisabled
				onClick={ () => {
					moved.current = way;
					onMove( to );
				} }
			/>
		);
	};

	return count > 1 ? (
		<span ref={ place } className="cwchoice-move">
			{ button( 'up', __( 'Move up', 'casoware-custom-choices' ) ) }
			{ button( 'down', __( 'Move down', 'casoware-custom-choices' ) ) }
		</span>
	) : null;
}

export const RemoveButton = ( {
	name,
	onClick,
}: {
	name: string;
	onClick: () => void;
} ) => (
	<Button
		icon="trash"
		size="small"
		isDestructive
		label={ named( __( 'Delete', 'casoware-custom-choices' ), name ) }
		onClick={ onClick }
	/>
);
