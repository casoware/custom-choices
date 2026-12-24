<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use RuntimeException;

/**
 * A definition cannot go to the trash, because an open cart or a published product still needs it.
 */
final class InUse extends RuntimeException {
	/**
	 * @param int|null $host_id A published product that the definition targets; null when a cart holds it.
	 */
	private function __construct( public readonly ?int $host_id ) {
		parent::__construct( null === $host_id ? 'An open cart uses the definition.' : "Product $host_id uses the definition." );
	}

	/**
	 * @throws self Always.
	 */
	public static function by( ?int $host_id ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		throw new self( $host_id );
	}
}
