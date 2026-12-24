<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use RuntimeException;

/** The current user may not import, or may not edit a product that the import is about. */
final class NotAllowed extends RuntimeException {
	private const CAPABILITY = 'cwchoice_manage';

	/**
	 * @throws self When the user lacks a capability.
	 */
	public static function check( int ...$host_ids ): void {
		if ( ! self::may( ...$host_ids ) ) {
			throw new self( 'The user may not import dropdowns.' );
		}
	}

	/** Whether the current user may import, and edit all of these products. */
	public static function may( int ...$host_ids ): bool {
		return current_user_can( self::CAPABILITY ) && array() === array_filter( $host_ids, static fn( int $id ): bool => ! current_user_can( 'edit_post', $id ) );
	}
}
