<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use RuntimeException;

/**
 * The database refused a statement or cannot be reached. Nothing that a shopper or merchant did is wrong.
 */
final class StorageFailure extends RuntimeException {
	/**
	 * Whether the statement lost against a simultaneous one, so that sending it again can work. The server ends
	 * the message of a deadlock, a lock wait timeout and a snapshot conflict like this.
	 */
	public function lost_a_race(): bool {
		return str_ends_with( rtrim( $this->getMessage() ), 'try restarting transaction' );
	}
}
