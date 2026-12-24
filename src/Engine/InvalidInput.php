<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use InvalidArgumentException;

/**
 * A document that cannot be read. It carries every issue that was found, in a stable order.
 */
final class InvalidInput extends InvalidArgumentException {
	/**
	 * @param non-empty-list<Issue> $issues
	 */
	private function __construct( public readonly array $issues ) {
		parent::__construct( $issues[0]->error->value . ' at "' . $issues[0]->path . '"' );
	}

	/**
	 * @param list<Issue> $issues
	 * @throws self When there are issues.
	 */
	public static function throw_if( array $issues ): void {
		if ( array() !== $issues ) {
			self::raise( $issues );
		}
	}

	/**
	 * The document as a whole cannot be read.
	 *
	 * @throws self Always.
	 */
	public static function refuse( IssueCode $code ): never {
		self::raise( array( new Issue( $code ) ) );
	}

	/**
	 * @param non-empty-list<Issue> $issues
	 */
	private static function raise( array $issues ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		throw new self( $issues );
	}
}
