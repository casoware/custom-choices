import { Button, Modal } from '@wordpress/components';
import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Asks before something happens.
 *
 * @param props
 * @param props.title
 * @param props.action        Label of the button.
 * @param props.isDestructive Whether the button warns.
 * @param props.onConfirm
 * @param props.onClose
 * @param props.children
 */
export const ConfirmDialog = ( {
	title,
	action,
	isDestructive = false,
	onConfirm,
	onClose,
	children,
}: {
	title: string;
	action: string;
	isDestructive?: boolean;
	onConfirm: () => void;
	onClose: () => void;
	children: ReactNode;
} ) => (
	<Modal
		title={ title }
		onRequestClose={ onClose }
		size="medium"
		className="cwchoice-dialog"
	>
		{ children }
		<div className="cwchoice-dialog__buttons">
			<Button variant="tertiary" size="compact" onClick={ onClose }>
				{ __( 'Cancel', 'casoware-custom-choices' ) }
			</Button>
			<Button
				variant="primary"
				size="compact"
				isDestructive={ isDestructive }
				onClick={ () => {
					onClose();
					onConfirm();
				} }
			>
				{ action }
			</Button>
		</div>
	</Modal>
);
