<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;
use RuntimeException;

/** An operation of the import is not carried out. Nothing was changed. */
final class ImportRefused extends RuntimeException {
	/**
	 * @param non-empty-list<Problem> $problems
	 */
	public function __construct( public readonly array $problems ) {
		parent::__construct( "{$problems[0]->error->value} at \"{$problems[0]->path}\": {$problems[0]->reason}" );
	}

	/**
	 * @throws self Always.
	 */
	public static function because( IssueCode $error, string $path, string $reason ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		throw new self( array( new Problem( $error, $path, $reason ) ) );
	}

	/**
	 * @param list<Problem> $problems
	 * @throws self When there are problems.
	 */
	public static function throw_if( array $problems ): void {
		if ( array() !== $problems ) {
			throw new self( $problems ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		}
	}
}
