<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

use Casoware\CustomChoices\Storage\StorageFailure;
use Throwable;

/** What the log says about an error while a cart or an order is handled. */
final class ErrorText {
	/** What another extension says can contain what the shopper wrote, so of that only the place is noted. */
	public static function of( Throwable $error ): string {
		while ( ! $error instanceof StorageFailure && null !== $error->getPrevious() ) {
			$error = $error->getPrevious();
		}

		return $error instanceof StorageFailure ? $error->getMessage() : $error::class . ' in ' . basename( $error->getFile() ) . ":{$error->getLine()}";
	}
}
