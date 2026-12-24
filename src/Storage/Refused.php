<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\IssueCode;
use RuntimeException;

/**
 * The stored state does not allow the operation, for example because it changed since the caller read it.
 */
final class Refused extends RuntimeException {
	private function __construct( public readonly IssueCode $error ) {
		parent::__construct( $error->value );
	}

	/**
	 * @throws self Always.
	 */
	public static function because( IssueCode $error ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		throw new self( $error );
	}
}
